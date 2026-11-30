#!/usr/bin/env bash
# Cài nền tảng camera (đếm lượt khách + nhận diện khuôn mặt) trên Ubuntu: Docker, image Camera Intelligence, model AI,
# trợ giúp để trang Cài đặt tự BẬT/TẮT dịch vụ. Tự chạy trong install-ubuntu.sh / update.sh.
#   sudo bash scripts/install-camera-helper.sh
# Dịch vụ chỉ chạy khi Cài đặt bật "Nhận diện khuôn mặt" + "Camera cửa" và có camera RTSP; tắt nhận diện thì tự dừng
# và không tự chạy lại khi bật máy. Website (www-data) không chạy lệnh root tùy ý: sudoers chỉ cho phép đúng
# 6 lệnh của /usr/local/sbin/qlbh-camera-platform (file thuộc root).
set -euo pipefail
APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
WEB_USER="${WEB_USER:-www-data}"
PHP_BIN="${PHP_BIN:-$(command -v php || true)}"
HELPER=/usr/local/sbin/qlbh-camera-platform

[[ $EUID -eq 0 ]] || { echo "Hãy chạy bằng root: sudo bash $0" >&2; exit 1; }
[[ -d $APP_DIR/camera-intelligence && -f $APP_DIR/scripts/camera-platform-control.sh ]] || { echo "Không thấy camera-intelligence hoặc scripts/camera-platform-control.sh trong dự án." >&2; exit 1; }

if ! command -v docker >/dev/null 2>&1; then
    apt-get install -y docker.io
fi
if ! docker compose version >/dev/null 2>&1; then
    apt-get install -y docker-compose-v2 || apt-get install -y docker-compose-plugin
fi
docker compose version >/dev/null 2>&1 || { echo "Không cài được Docker Compose v2." >&2; exit 1; }
systemctl enable --now docker

install -d -m 755 -o root -g root /etc/qlbh
printf '%s\n' "$APP_DIR" > /etc/qlbh/app_dir
chmod 644 /etc/qlbh/app_dir
install -m 755 -o root -g root "$APP_DIR/scripts/camera-platform-control.sh" "$HELPER"

SUDOERS=/etc/sudoers.d/qlbh-camera
TMP="$(mktemp)"
{
    for action in start stop restart refresh status build; do
        printf '%s ALL=(root) NOPASSWD: %s %s\n' "$WEB_USER" "$HELPER" "$action"
    done
} > "$TMP"
if visudo -cf "$TMP" >/dev/null 2>&1; then
    install -m 440 -o root -g root "$TMP" "$SUDOERS"
else
    echo "File sudoers không hợp lệ, không cài." >&2; rm -f "$TMP"; exit 1
fi
rm -f "$TMP"

echo "Dựng image Camera Intelligence và tải model AI (cần Internet, vài phút lần đầu)..."
"$HELPER" build

# Đồng bộ ngay theo Cài đặt hiện tại (chạy bằng user web để config.yaml thuộc đúng chủ). Lần cài đầu chưa có
# database/camera nên bước này có thể báo "dừng" — bình thường.
if [[ -n $PHP_BIN && -f $APP_DIR/.env ]]; then
    if id "$WEB_USER" >/dev/null 2>&1; then
        (cd "$APP_DIR" && sudo -u "$WEB_USER" "$PHP_BIN" artisan camera-platform:sync) \
            || echo "  (Chưa đồng bộ được theo Cài đặt — sẽ tự chạy khi bạn bật nhận diện và lưu camera.)"
    fi
fi
echo "  ✓ Nền tảng camera đã cài. Bật/tắt Nhận diện khuôn mặt trong Cài đặt sẽ tự chạy/dừng dịch vụ."
