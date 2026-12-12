#!/usr/bin/env bash
# Cài (hoặc sửa) lịch chạy nền của QLBH trên Ubuntu: cron chạy "artisan schedule:run" mỗi phút bằng user web.
# Được install-ubuntu.sh và update.sh gọi tự động; có thể chạy riêng:  sudo bash scripts/install-ubuntu-scheduler.sh
set -uo pipefail
APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
WEB_USER="${WEB_USER:-www-data}"
PHP_BIN="${PHP_BIN:-$(command -v php || true)}"
[[ $EUID -eq 0 ]] || { echo "Hãy chạy bằng root: sudo bash $0" >&2; exit 1; }
[[ -n $PHP_BIN && -x $PHP_BIN ]] || { echo "Không tìm thấy PHP CLI." >&2; exit 1; }
[[ -f $APP_DIR/artisan ]] || { echo "Không thấy artisan trong $APP_DIR" >&2; exit 1; }

# Đảm bảo dịch vụ cron có và đang chạy.
if ! systemctl list-unit-files cron.service >/dev/null 2>&1; then apt-get install -y cron; fi
systemctl enable --now cron >/dev/null 2>&1 || true

mkdir -p "$APP_DIR/storage/logs"
chown -R "$WEB_USER":"$WEB_USER" "$APP_DIR/storage" "$APP_DIR/bootstrap/cache" 2>/dev/null || true

# Dùng /etc/cron.d (có PATH, user và log lỗi rõ ràng) thay cho crontab riêng của user.
# Lưu ý: tên file trong /etc/cron.d không được có dấu chấm.
cat > /etc/cron.d/qlbh-scheduler <<CRON
# QLBH: Laravel scheduler mỗi phút (sao lưu tự động, nhắc việc, dọn dữ liệu). Lỗi (nếu có) ghi vào storage/logs/scheduler-error.log
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
* * * * * ${WEB_USER} if [ -f '${APP_DIR}/storage/app/installed' ]; then cd '${APP_DIR}' && '${PHP_BIN}' artisan schedule:run >/dev/null 2>>'${APP_DIR}/storage/logs/scheduler-error.log'; fi
CRON
chmod 644 /etc/cron.d/qlbh-scheduler

# Bỏ dòng cron cũ trong crontab của user web (tránh chạy trùng 2 lần mỗi phút).
OLD="$(crontab -u "$WEB_USER" -l 2>/dev/null || true)"
if grep -qF 'schedule:run' <<<"$OLD"; then
    grep -vF 'schedule:run' <<<"$OLD" | sed '/^$/d' | crontab -u "$WEB_USER" - 2>/dev/null || true
fi
systemctl reload cron >/dev/null 2>&1 || systemctl restart cron >/dev/null 2>&1 || true

# Trước khi hoàn tất /setup, Laravel chưa có kết nối database ứng dụng; không chạy
# scheduler trong trạng thái này vì cache/session có thể còn trỏ tới database mẫu.
if [[ ! -f "$APP_DIR/storage/app/installed" ]]; then
    echo "✓ Đã cài lịch chạy nền; sẽ bắt đầu chạy sau khi hoàn tất /setup."
    exit 0
fi

# Chạy thử ngay một lần bằng đúng user web để phát hiện lỗi quyền/PHP sớm.
if OUT="$(cd "$APP_DIR" && sudo -u "$WEB_USER" "$PHP_BIN" artisan schedule:run 2>&1)"; then
    echo "✓ Đã cài lịch chạy nền (/etc/cron.d/qlbh-scheduler) và chạy thử thành công."
else
    echo "✗ Đã cài cron nhưng chạy thử schedule:run bị lỗi:" >&2
    echo "$OUT" | tail -n 15 >&2
    echo "  Kiểm tra .env, quyền thư mục storage và kết nối database rồi chạy: sudo bash scripts/qlbh-doctor.sh" >&2
    exit 1
fi
