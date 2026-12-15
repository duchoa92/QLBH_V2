#!/usr/bin/env bash
# Install a narrowly scoped sudo entry so the authenticated web updater can
# apply only a staged QLBH runtime package through the guarded helper.
set -euo pipefail
APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
WEB_USER="${WEB_USER:-www-data}"
HELPER="/usr/local/sbin/qlbh-web-update"
SUDOERS="/etc/sudoers.d/qlbh-web-update"

[[ $EUID -eq 0 ]] || { echo 'Cần chạy script này bằng root.' >&2; exit 1; }
id "$WEB_USER" >/dev/null 2>&1 || { echo "Không tìm thấy tài khoản web $WEB_USER." >&2; exit 1; }
[[ -f "$APP_DIR/scripts/apply-web-update.sh" ]] || { echo 'Thiếu scripts/apply-web-update.sh.' >&2; exit 1; }

install -o root -g root -m 0755 "$APP_DIR/scripts/apply-web-update.sh" "$HELPER"
install -d -o root -g root -m 0755 /etc/qlbh
printf 'APP_DIR=%q\nWEB_USER=%q\n' "$APP_DIR" "$WEB_USER" > /etc/qlbh/web-updater.conf
chown root:root /etc/qlbh/web-updater.conf
chmod 0644 /etc/qlbh/web-updater.conf
printf '%s ALL=(root) NOPASSWD: %s\n' "$WEB_USER" "$HELPER" > "$SUDOERS"
chown root:root "$SUDOERS"
chmod 0440 "$SUDOERS"
visudo -cf "$SUDOERS"
install -d -o "$WEB_USER" -g "$WEB_USER" -m 0750 "$APP_DIR/storage/app/software-updates/packages" "$APP_DIR/storage/app/software-updates/jobs"
install -d -o root -g root -m 0750 /var/backups/qlbh-web-updates
PHP_VERSION="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || true)"
FPM_CONF="/etc/php/$PHP_VERSION/fpm/conf.d/99-qlbh-web-update.ini"
if [[ -n $PHP_VERSION && -d "$(dirname "$FPM_CONF")" ]]; then
    printf 'upload_max_filesize=512M\npost_max_size=520M\nmax_execution_time=900\nmax_input_time=900\n' > "$FPM_CONF"
    chown root:root "$FPM_CONF"
    chmod 0644 "$FPM_CONF"
    systemctl reload "php${PHP_VERSION}-fpm" 2>/dev/null || true
fi
SITE=/etc/nginx/sites-available/qlbh
if [[ -f $SITE ]] && grep -q 'client_max_body_size' "$SITE"; then
    sed -i -E 's/client_max_body_size[[:space:]]+[^;]+;/client_max_body_size 512M;/' "$SITE"
    if nginx -t >/dev/null 2>&1; then systemctl reload nginx 2>/dev/null || true; fi
fi
echo 'Đã cài helper cập nhật web có giới hạn quyền.'
