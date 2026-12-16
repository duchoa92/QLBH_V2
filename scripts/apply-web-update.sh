#!/usr/bin/env bash
# Root helper for a validated, staged QLBH runtime archive only.
set -Eeuo pipefail
CONFIG=/etc/qlbh/web-updater.conf
[[ -f $CONFIG ]] || { echo 'Chưa cài cấu hình qlbh web updater.' >&2; exit 2; }
# shellcheck disable=SC1090
source "$CONFIG"

[[ ${1:-} == apply && $# -eq 3 ]] || { echo 'Sai cú pháp helper cập nhật.' >&2; exit 2; }
OPERATION_ID="$2"
PACKAGE_PATH="$3"
[[ $OPERATION_ID =~ ^[0-9a-fA-F-]{36}$ ]] || { echo 'Mã tác vụ không hợp lệ.' >&2; exit 2; }
APP_DIR="$(realpath -e -- "$APP_DIR")"
PACKAGE_PATH="$(realpath -e -- "$PACKAGE_PATH")"
PACKAGES_DIR="$(realpath -e -- "$APP_DIR/storage/app/software-updates/packages")"
[[ $PACKAGE_PATH == "$PACKAGES_DIR/$OPERATION_ID.zip" || $PACKAGE_PATH == "$PACKAGES_DIR/$OPERATION_ID.tar.gz" ]] || { echo 'File không nằm trong kho cập nhật đã định danh.' >&2; exit 2; }
[[ -f $PACKAGE_PATH ]] || { echo 'Không tìm thấy gói cập nhật.' >&2; exit 2; }
[[ $(stat -c %U "$PACKAGE_PATH") == "$WEB_USER" ]] || { echo 'File gói cập nhật không thuộc tài khoản web.' >&2; exit 2; }

JOBS_DIR="$APP_DIR/storage/app/software-updates/jobs"
STATUS_FILE="$JOBS_DIR/$OPERATION_ID.json"
STAGE="$(mktemp -d /tmp/qlbh-web-update.XXXXXX)"
BACKUP="/var/backups/qlbh-web-updates/$OPERATION_ID.tar.gz"
LOCK=/run/lock/qlbh-web-update.lock
cleanup() {
    rm -rf -- "$STAGE"
    rm -f -- "$PACKAGE_PATH"
}
trap cleanup EXIT

mkdir -p "$(dirname "$LOCK")"
exec 9>"$LOCK"
flock -n 9 || { echo 'Đã có một tác vụ cập nhật khác đang chạy.' >&2; exit 3; }
# Remove leftovers from an updater process interrupted before its EXIT trap ran.
find /tmp -maxdepth 1 -type d \( -name 'qlbh-web-update.*' -o -name 'qlbh-web-restore.*' \) ! -path "$STAGE" -exec rm -rf -- {} +
find "$PACKAGES_DIR" -maxdepth 1 -type f \( -name '*.zip' -o -name '*.tar.gz' \) -mmin +1440 -delete

write_status() {
    local state="$1" message="$2" percent="$3"
    python3 - "$STATUS_FILE" "$state" "$message" "$percent" <<'PY'
import datetime, json, os, sys, tempfile
path, state, message, percent = sys.argv[1:]
folder = os.path.dirname(path)
os.makedirs(folder, exist_ok=True)
fd, tmp = tempfile.mkstemp(prefix='.update-', dir=folder)
with os.fdopen(fd, 'w', encoding='utf-8') as out:
    json.dump({'state': state, 'message': message, 'percent': int(percent), 'updated_at': datetime.datetime.now(datetime.timezone.utc).isoformat()}, out, ensure_ascii=False)
os.chmod(tmp, 0o664)
os.replace(tmp, path)
PY
    chown "$WEB_USER":"$WEB_USER" "$STATUS_FILE"
}

write_status running 'Đang kiểm tra gói cập nhật...' 10

python3 - "$PACKAGE_PATH" "$STAGE" <<'PY'
import pathlib, sys, tarfile, zipfile
archive, dest = pathlib.Path(sys.argv[1]), pathlib.Path(sys.argv[2]).resolve()
def target(name):
    p = pathlib.PurePosixPath(name)
    if p.is_absolute() or '..' in p.parts or '\\' in name:
        raise SystemExit('Gói có đường dẫn không an toàn: ' + name)
    out = (dest / pathlib.Path(*p.parts)).resolve()
    if out != dest and dest not in out.parents:
        raise SystemExit('Gói thoát khỏi thư mục tạm.')
    return out
if archive.name.endswith('.zip'):
    with zipfile.ZipFile(archive) as z:
        for item in z.infolist():
            mode = (item.external_attr >> 16) & 0o170000
            if mode == 0o120000:
                raise SystemExit('Không chấp nhận symbolic link trong gói.')
            out = target(item.filename)
            if item.is_dir(): out.mkdir(parents=True, exist_ok=True)
            else:
                out.parent.mkdir(parents=True, exist_ok=True)
                with z.open(item) as src, out.open('wb') as dst:
                    while chunk := src.read(1024 * 1024): dst.write(chunk)
else:
    with tarfile.open(archive, 'r:gz') as t:
        for item in t.getmembers():
            out = target(item.name)
            if item.issym() or item.islnk() or not (item.isdir() or item.isfile()):
                raise SystemExit('Không chấp nhận link hoặc loại file đặc biệt trong gói.')
            if item.isdir(): out.mkdir(parents=True, exist_ok=True)
            else:
                src = t.extractfile(item)
                if src is None: raise SystemExit('Không đọc được file trong gói.')
                out.parent.mkdir(parents=True, exist_ok=True)
                with src, out.open('wb') as dst:
                    while chunk := src.read(1024 * 1024): dst.write(chunk)
PY

SOURCE="$STAGE"
while [[ ! -f $SOURCE/artisan ]]; do
    NEXT="$(find "$SOURCE" -mindepth 2 -maxdepth 2 -type f -name artisan -printf '%h\n' -quit)"
    [[ -n $NEXT ]] || { write_status failed 'Gói không có artisan ở thư mục gốc.' 100; exit 4; }
    SOURCE="$NEXT"
done
for required in app bootstrap config database lang routes resources/views composer.json composer.lock public/build/manifest.json scripts/apply-web-update.sh; do
    [[ -e $SOURCE/$required ]] || { write_status failed "Gói thiếu thành phần: $required" 100; exit 4; }
done

# Reuse the installed Composer dependencies only when the package lockfile is
# identical. This allows small app-only update ZIPs without risking a broken
# runtime when dependencies changed.
if [[ ! -f $SOURCE/vendor/autoload.php ]]; then
    if [[ ! -f $APP_DIR/vendor/autoload.php ]]; then
        write_status failed 'Gói thiếu vendor/autoload.php và server chưa có vendor hiện tại để dùng lại. Hãy tải gói runtime QLBH-Ubuntu-Server.tar.gz đầy đủ.' 100
        exit 4
    fi
    if ! cmp -s -- "$SOURCE/composer.lock" "$APP_DIR/composer.lock"; then
        write_status failed 'Gói không có vendor/autoload.php và composer.lock khác phiên bản server. Hãy tải gói runtime Ubuntu đầy đủ có kèm vendor/.' 100
        exit 4
    fi
fi

write_status running 'Đang sao lưu mã hiện tại...' 25
BACKUP_PATHS=()
for item in app bootstrap config database lang public routes resources/views scripts vendor artisan composer.json composer.lock release.json; do
    [[ -e $APP_DIR/$item ]] && BACKUP_PATHS+=("$item")
done
tar -czf "$BACKUP" -C "$APP_DIR" --exclude=storage --exclude=bootstrap/cache "${BACKUP_PATHS[@]}" 2>/dev/null || {
    write_status failed 'Không tạo được bản sao lưu mã hiện tại.' 100; exit 5;
}

write_status running 'Đang chép bản runtime mới; giữ nguyên .env và dữ liệu...' 45
for item in app config database lang routes vendor resources/views; do
    [[ -d $SOURCE/$item ]] || continue
    mkdir -p "$APP_DIR/$item"
    rsync -a --delete "$SOURCE/$item/" "$APP_DIR/$item/"
done
mkdir -p "$APP_DIR/bootstrap" "$APP_DIR/public"
rsync -a --delete --exclude='cache/' "$SOURCE/bootstrap/" "$APP_DIR/bootstrap/"
rsync -a --delete --exclude='hot' --exclude='certs/' --exclude='storage' "$SOURCE/public/" "$APP_DIR/public/"
for item in artisan composer.json composer.lock release.json .env.example README.md; do
    [[ ! -f $SOURCE/$item ]] || cp -f "$SOURCE/$item" "$APP_DIR/$item"
done
if [[ -d $SOURCE/scripts ]]; then
    mkdir -p "$APP_DIR/scripts"
    rsync -a "$SOURCE/scripts/" "$APP_DIR/scripts/"
fi
for item in deploy/camera-platform camera-intelligence; do
    [[ ! -d $SOURCE/$item ]] || { mkdir -p "$APP_DIR/$item"; rsync -a "$SOURCE/$item/" "$APP_DIR/$item/"; }
done
chmod +x "$APP_DIR"/scripts/*.sh 2>/dev/null || true

restore_code() {
    local restore_root
    restore_root="$(mktemp -d /tmp/qlbh-web-restore.XXXXXX)"
    tar -xzf "$BACKUP" -C "$restore_root" --no-same-owner || { rm -rf -- "$restore_root"; return 1; }
    for item in app bootstrap config database lang public routes vendor; do
        [[ -d $restore_root/$item ]] || continue
        mkdir -p "$APP_DIR/$item"
        if [[ $item == bootstrap ]]; then
            rsync -a --delete --exclude='cache/' "$restore_root/$item/" "$APP_DIR/$item/" || { rm -rf -- "$restore_root"; return 1; }
        elif [[ $item == public ]]; then
            rsync -a --delete --exclude='hot' --exclude='certs/' --exclude='storage' "$restore_root/$item/" "$APP_DIR/$item/" || { rm -rf -- "$restore_root"; return 1; }
        else
            rsync -a --delete "$restore_root/$item/" "$APP_DIR/$item/" || { rm -rf -- "$restore_root"; return 1; }
        fi
    done
    for item in resources/views scripts; do
        [[ -d $restore_root/$item ]] || continue
        mkdir -p "$APP_DIR/$item"
        rsync -a --delete "$restore_root/$item/" "$APP_DIR/$item/" || { rm -rf -- "$restore_root"; return 1; }
    done
    for item in artisan composer.json composer.lock release.json; do
        [[ ! -f $restore_root/$item ]] || cp -f "$restore_root/$item" "$APP_DIR/$item"
    done
    rm -rf -- "$restore_root"
}

PHP_BIN="$(command -v php || true)"
[[ -x $PHP_BIN ]] || { write_status failed 'Không tìm thấy PHP CLI để chạy migration.' 100; exit 6; }
write_status running 'Đang cập nhật database và xóa cache...' 72
if ! (cd "$APP_DIR" && runuser -u "$WEB_USER" -- "$PHP_BIN" artisan migrate --force --no-interaction && runuser -u "$WEB_USER" -- "$PHP_BIN" artisan optimize:clear); then
    restore_code || echo 'Khôi phục mã cũ gặp lỗi; cần chạy phục hồi thủ công từ bản backup.' >&2
    chown -R "$WEB_USER":"$WEB_USER" "$APP_DIR/storage" "$APP_DIR/bootstrap/cache" 2>/dev/null || true
    write_status failed "Cập nhật thất bại; đã khôi phục mã cũ. Bản sao dự phòng: $BACKUP. Kiểm tra log và migration." 100
    exit 7
fi

chown -R "$WEB_USER":"$WEB_USER" "$APP_DIR/storage" "$APP_DIR/bootstrap/cache" "$APP_DIR/public/build" 2>/dev/null || true
install -o root -g root -m 0755 "$APP_DIR/scripts/apply-web-update.sh" /usr/local/sbin/qlbh-web-update
if command -v nginx >/dev/null 2>&1 && systemctl list-unit-files nginx.service >/dev/null 2>&1; then
    if ! nginx -t; then
        write_status failed 'Mã đã cập nhật nhưng cấu hình Nginx không hợp lệ. Web chưa thể khởi động; kiểm tra sudo nginx -t và sudo journalctl -u nginx.' 100
        exit 8
    fi
    if ! systemctl enable nginx; then
        write_status failed 'Mã đã cập nhật nhưng không bật được Nginx khởi động cùng hệ thống. Kiểm tra sudo systemctl status nginx.' 100
        exit 8
    fi
    mapfile -t PHP_FPM_SERVICES < <(nginx -T 2>/dev/null | grep -oE '/run/php/php[0-9]+\.[0-9]+-fpm\.sock' | sort -u | sed -E 's#^/run/php/(php[0-9]+\.[0-9]+)-fpm\.sock$#\1-fpm.service#')
    for service in "${PHP_FPM_SERVICES[@]}"; do
        if systemctl is-active --quiet "$service"; then
            if ! systemctl reload "$service" && ! systemctl restart "$service"; then
                write_status failed "Mã đã cập nhật nhưng không khởi động lại được $service. Kiểm tra sudo systemctl status $service và journalctl -u $service." 100
                exit 8
            fi
        elif ! systemctl enable --now "$service"; then
            write_status failed "Mã đã cập nhật nhưng PHP-FPM $service không khởi động được. Kiểm tra sudo systemctl status $service và journalctl -u $service." 100
            exit 8
        fi
    done
    if ! systemctl is-active --quiet nginx && ! systemctl start nginx; then
        write_status failed 'Mã đã cập nhật nhưng Nginx không khởi động được. Kiểm tra sudo systemctl status nginx và sudo journalctl -u nginx.' 100
        exit 8
    fi
    mapfile -t NGINX_PORTS < <(nginx -T 2>/dev/null | awk '$1 == "listen" { endpoint=$2; sub(/;.*/, "", endpoint); if (endpoint ~ /:[0-9]+$/) sub(/^.*:/, "", endpoint); if (endpoint ~ /^[0-9]+$/) print endpoint }' | sort -un)
    LISTENING=0
    for port in "${NGINX_PORTS[@]}"; do
        if ss -ltnH "sport = :$port" 2>/dev/null | grep -q .; then LISTENING=1; break; fi
    done
    if [[ $LISTENING -eq 0 ]]; then
        if ! systemctl restart nginx; then
            write_status failed 'Mã đã cập nhật nhưng Nginx không khởi động lại được. Kiểm tra sudo systemctl status nginx và sudo journalctl -u nginx.' 100
            exit 8
        fi
        for port in "${NGINX_PORTS[@]}"; do
            if ss -ltnH "sport = :$port" 2>/dev/null | grep -q .; then LISTENING=1; break; fi
        done
    fi
    if [[ $LISTENING -eq 0 ]]; then
        write_status failed 'Mã đã cập nhật nhưng Nginx chưa lắng nghe cổng web. Kiểm tra sudo systemctl status nginx và sudo journalctl -u nginx.' 100
        exit 8
    fi
fi
write_status success 'Cập nhật thành công. .env, database và storage được giữ nguyên.' 100
