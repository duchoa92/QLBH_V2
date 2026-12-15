#!/usr/bin/env bash
# Cập nhật QLBH trên Ubuntu: lấy mã mới từ GitHub, cài thư viện, cập nhật database, BUILD giao diện ngay trên server, xóa cache.
#   sudo bash scripts/update.sh              # cập nhật đầy đủ (có build giao diện)
#   sudo bash scripts/update.sh --no-build   # không build (khi public/build đã được đẩy sẵn lên GitHub)
#   sudo bash scripts/update.sh --no-pull    # không git pull (đã chép mã tay), chỉ cài thư viện + build
set -euo pipefail
APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
WEB_USER="www-data"
DO_BUILD=1; DO_PULL=1; OFFLINE=0
for arg in "$@"; do
    case "$arg" in
        --no-build) DO_BUILD=0 ;;
        --no-pull) DO_PULL=0 ;;
        --offline) OFFLINE=1; DO_PULL=0; DO_BUILD=0 ;;
        -h|--help) sed -n '2,5p' "$0"; exit 0 ;;
        *) echo "Tham số không hợp lệ: $arg" >&2; exit 2 ;;
    esac
done
log() { printf '\n==> %s\n' "$*"; }
[[ $EUID -eq 0 ]] || { echo "Hãy chạy bằng root: sudo bash $0" >&2; exit 1; }
cd "$APP_DIR"
export COMPOSER_ALLOW_SUPERUSER=1
PHP_BIN="$(command -v php)"
[[ -n $PHP_BIN ]] || { echo "Không tìm thấy PHP CLI. Hãy kiểm tra/cài PHP trước khi cập nhật." >&2; exit 20; }
COMPOSER_BIN="$(command -v composer 2>/dev/null || true)"
if [[ -z $COMPOSER_BIN && -f $APP_DIR/composer.phar ]]; then COMPOSER_BIN="$APP_DIR/composer.phar"; fi

# Lấy mã mới, chịu được 2 tình huống hay gặp:
#  1) File chưa được Git theo dõi (vd. public/build/assets/*, public/certs/rootCA.crt) trùng tên với file bản mới sắp thêm:
#     "untracked working tree files would be overwritten" -> chuyển sang /var/backups/untracked-<ngày-giờ>/ rồi pull.
#  2) Lịch sử kho bị viết lại (force-push) hoặc đổi sang kho khác: "Not possible to fast-forward" -> lưu bản cũ vào
#     nhánh backup-<ngày-giờ> (+ file .patch cho sửa đổi chưa commit) rồi đồng bộ cứng theo GitHub.
git_pull_safe() {
    local br stamp d f
    br="$(git rev-parse --abbrev-ref HEAD)"
    if [[ $br == HEAD ]]; then git pull --ff-only; return; fi   # đang ở trạng thái detached: không tự đoán nhánh
    git fetch origin "$br"
    stamp="$(date +%F-%H%M)"
    d="/var/backups/untracked-$stamp"
    git diff --name-only --diff-filter=A HEAD FETCH_HEAD | while IFS= read -r f; do
        if [[ -e $f ]] && ! git ls-files --error-unmatch "$f" >/dev/null 2>&1; then
            mkdir -p "$d/$(dirname "$f")" && mv "$f" "$d/$f" && echo "Đã chuyển file trùng sang $d/$f"
        fi
    done
    if ! git pull --ff-only; then
        echo "⚠ Lịch sử kho khác với server (kho bị viết lại hoặc đổi kho). Lưu bản cũ rồi đồng bộ theo GitHub..."
        mkdir -p /var/backups
        git branch "backup-$stamp" HEAD
        git diff HEAD > "/var/backups/local-changes-backup-$stamp.patch" 2>/dev/null || true
        [[ -s /var/backups/local-changes-backup-$stamp.patch ]] || rm -f "/var/backups/local-changes-backup-$stamp.patch"
        git reset --hard FETCH_HEAD
        echo "Đã đồng bộ theo origin/$br. Bản cũ lưu ở nhánh backup-$stamp."
    fi
}

if [[ $DO_PULL -eq 1 ]]; then
    log "Lấy mã mới từ GitHub"
    git config --global --add safe.directory "$APP_DIR" >/dev/null 2>&1 || true
    # Nếu public/build được Git theo dõi, bỏ thay đổi do lần build trước để git pull không bị xung đột.
    if git ls-files --error-unmatch public/build >/dev/null 2>&1; then git checkout -- public/build 2>/dev/null || true; fi
    git_pull_safe
fi

log "Cài thư viện PHP"
if [[ $OFFLINE -eq 1 ]]; then
    [[ -n $COMPOSER_BIN ]] || { echo "Gói offline thiếu composer.phar; hãy tạo lại gói Ubuntu đầy đủ." >&2; exit 20; }
    [[ -f vendor/autoload.php ]] || { echo "Gói cập nhật offline thiếu vendor/autoload.php; hãy bổ sung vendor/ hoặc dùng cập nhật online." >&2; exit 20; }
    [[ -f public/build/manifest.json ]] || { echo "Gói cập nhật offline thiếu public/build/manifest.json; hãy bổ sung public/build/ hoặc cập nhật online." >&2; exit 20; }
    "$PHP_BIN" "$COMPOSER_BIN" dump-autoload --no-dev --optimize --no-interaction
    "$PHP_BIN" artisan package:discover --ansi
else
    [[ -n $COMPOSER_BIN ]] || { echo "Không tìm thấy Composer. Cài Composer rồi thử lại." >&2; exit 20; }
    "$PHP_BIN" "$COMPOSER_BIN" install --no-dev --optimize-autoloader --no-interaction
fi

log "Cập nhật database"
"$PHP_BIN" artisan migrate --force

if [[ $DO_BUILD -eq 1 && -f package.json ]]; then
    log "Build giao diện trên server (có thể mất 1–5 phút)"
    if ! command -v npm >/dev/null 2>&1; then
        curl -fsSL https://deb.nodesource.com/setup_22.x | bash -
        apt-get install -y nodejs
    fi
    # Máy ít RAM: thêm swap tạm nếu dưới ~1.5 GB để build không bị kill
    MEM_MB="$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo)"
    if [[ ${MEM_MB:-0} -lt 1500 && ! -f /swapfile && $(swapon --show --noheadings | wc -l) -eq 0 ]]; then
        echo "RAM ${MEM_MB} MB: tạo swap 2 GB tạm thời để build"
        fallocate -l 2G /swapfile && chmod 600 /swapfile && mkswap /swapfile >/dev/null && swapon /swapfile || true
    fi
    if [[ -f package-lock.json ]]; then npm ci --no-audit --no-fund; else npm install --no-audit --no-fund; fi
    npm run build
fi

if [[ $OFFLINE -eq 0 && -f "$APP_DIR/scripts/install-camera-helper.sh" && -d "$APP_DIR/camera-intelligence" ]] && command -v docker >/dev/null 2>&1; then
    log "Cập nhật nền tảng camera (image + trợ giúp bật/tắt theo Cài đặt)"
    WEB_USER="$WEB_USER" PHP_BIN="$PHP_BIN" bash "$APP_DIR/scripts/install-camera-helper.sh" || echo "Chưa cập nhật được nền tảng camera (xem lỗi ở trên)." >&2
fi

log "Cập nhật trợ giúp đổi IP cho trang Cài đặt"
bash "$APP_DIR/scripts/install-network-helper.sh" || echo "Chưa cài được trợ giúp đổi IP (xem lỗi ở trên)." >&2

log "Phân quyền và xóa cache"
chown -R "$WEB_USER":"$WEB_USER" storage bootstrap/cache 2>/dev/null || true
[[ -d public/build ]] && chown -R "$WEB_USER":"$WEB_USER" public/build 2>/dev/null || true
"$PHP_BIN" artisan optimize:clear
# optimize:clear chạy bằng root có thể tạo file thuộc root trong storage/bootstrap: trả lại quyền để cron (user web) ghi được.
chown -R "$WEB_USER":"$WEB_USER" storage bootstrap/cache 2>/dev/null || true

log "Kiểm tra lịch chạy nền (sao lưu tự động)"
WEB_USER="$WEB_USER" PHP_BIN="$PHP_BIN" bash "$APP_DIR/scripts/install-ubuntu-scheduler.sh" || echo "Lịch chạy nền chưa hoạt động (xem lỗi ở trên)." >&2
log "Cài helper tự cập nhật từ trang web"
WEB_USER="$WEB_USER" bash "$APP_DIR/scripts/install-web-updater.sh" || echo "Helper tự cập nhật web chưa sẵn sàng; hãy xem lỗi ở trên." >&2
for svc in $(systemctl list-units --type=service --no-legend 'php*-fpm.service' 2>/dev/null | awk '{print $1}'); do systemctl reload "$svc" 2>/dev/null || true; done

log "Xong. Trên điện thoại/trình duyệt hãy tải lại trang (Ctrl+Shift+R) hoặc xóa dữ liệu trang để lấy giao diện mới."
