#!/usr/bin/env bash
# Cài "trợ giúp đổi IP" để trang Cài đặt của website đổi được IP máy chủ mà không cần gõ lệnh. Tự chạy trong install-ubuntu.sh / update.sh.
#   sudo bash scripts/install-network-helper.sh
# Cách làm an toàn: website (www-data) KHÔNG chạy lệnh root tùy ý. Nó chỉ ghi một file yêu cầu rồi khởi động dịch vụ
# qlbh-ip-change (sudoers cho phép đúng một lệnh này). Dịch vụ chạy bản script thuộc root ở /usr/local/sbin (www-data không sửa được)
# và tự kiểm tra lại mọi giá trị.
set -euo pipefail
APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
WEB_USER="www-data"
[[ $EUID -eq 0 ]] || { echo "Hãy chạy bằng root: sudo bash $0" >&2; exit 1; }
[[ -f $APP_DIR/scripts/qlbh-backup-dir.sh ]] || { echo "Không thấy scripts/qlbh-backup-dir.sh" >&2; exit 1; }
[[ -f $APP_DIR/scripts/qlbh-remote-access.sh ]] || { echo "Không thấy scripts/qlbh-remote-access.sh" >&2; exit 1; }
[[ -f $APP_DIR/scripts/qlbh-screen-off.sh ]] || { echo "Không thấy scripts/qlbh-screen-off.sh" >&2; exit 1; }
[[ -f $APP_DIR/scripts/set-static-ip.sh ]] || { echo "Không thấy scripts/set-static-ip.sh" >&2; exit 1; }
SYSTEMCTL="$(command -v systemctl || true)"
[[ -n $SYSTEMCTL ]] || { echo "Máy không có systemd, bỏ qua." >&2; exit 0; }

install -d -m 755 -o root -g root /etc/qlbh /var/lib/qlbh
install -d -m 770 -o root -g "$WEB_USER" /var/lib/qlbh/inbox
install -m 755 -o root -g root "$APP_DIR/scripts/set-static-ip.sh" /usr/local/sbin/qlbh-set-static-ip
install -m 755 -o root -g root "$APP_DIR/scripts/qlbh-remote-access.sh" /usr/local/sbin/qlbh-remote-access
install -m 755 -o root -g root "$APP_DIR/scripts/qlbh-backup-dir.sh" /usr/local/sbin/qlbh-backup-dir
install -m 755 -o root -g root "$APP_DIR/scripts/qlbh-screen-off.sh" /usr/local/sbin/qlbh-screen-off
printf '%s\n' "$APP_DIR" > /etc/qlbh/app_dir
chmod 644 /etc/qlbh/app_dir

cat > /etc/systemd/system/qlbh-ip-change.service <<'UNIT'
[Unit]
Description=QLBH: đổi IP máy chủ theo yêu cầu từ trang Cài đặt
After=network-online.target

[Service]
Type=oneshot
ExecStart=/usr/local/sbin/qlbh-set-static-ip --apply-request
TimeoutStartSec=300
UNIT

# Tạo thư mục sao lưu (ổ đĩa do quản trị viên chọn) và cấp quyền cho website: không cần gõ sudo.
cat > /etc/systemd/system/qlbh-backup-dir.service <<'UNIT'
[Unit]
Description=QLBH: tạo thư mục sao lưu theo yêu cầu từ trang Cài đặt

[Service]
Type=oneshot
ExecStart=/usr/local/sbin/qlbh-backup-dir --apply-request
TimeoutStartSec=60
UNIT

# Bật/tắt "Truy cập từ xa" (Tailscale Funnel) từ trang Cài đặt.
cat > /etc/systemd/system/qlbh-remote-access.service <<'UNIT'
[Unit]
Description=QLBH: bật/tắt truy cập từ xa (Tailscale Funnel) theo yêu cầu từ trang Cài đặt
After=network-online.target

[Service]
Type=oneshot
ExecStart=/usr/local/sbin/qlbh-remote-access --apply-request
TimeoutStartSec=480
UNIT

# Tắt màn hình máy chủ (không tắt máy) từ nút ở menu nguồn.
cat > /etc/systemd/system/qlbh-screen-off.service <<'UNIT'
[Unit]
Description=QLBH: tắt màn hình máy chủ theo yêu cầu từ website

[Service]
Type=oneshot
ExecStart=/usr/local/sbin/qlbh-screen-off
TimeoutStartSec=30
UNIT

# Khởi động lại / tắt máy từ trang Cài đặt: chờ 3 giây để trình duyệt nhận được phản hồi rồi mới thực hiện.
for pair in "reboot:reboot:Khởi động lại" "poweroff:poweroff:Tắt"; do
    IFS=: read -r unit cmd label <<<"$pair"
    cat > "/etc/systemd/system/qlbh-${unit}.service" <<UNIT
[Unit]
Description=QLBH: ${label} máy chủ theo yêu cầu từ trang Cài đặt

[Service]
Type=oneshot
ExecStartPre=/bin/sleep 3
ExecStart=${SYSTEMCTL} ${cmd}
UNIT
done

SUDOERS=/etc/sudoers.d/qlbh-network
TMP="$(mktemp)"
{
    for svc in qlbh-ip-change qlbh-reboot qlbh-poweroff qlbh-screen-off qlbh-remote-access qlbh-backup-dir; do
        printf '%s ALL=(root) NOPASSWD: %s start --no-block %s.service\n' "$WEB_USER" "$SYSTEMCTL" "$svc"
    done
} > "$TMP"
if visudo -cf "$TMP" >/dev/null 2>&1; then install -m 440 -o root -g root "$TMP" "$SUDOERS"; else echo "File sudoers không hợp lệ, không cài." >&2; rm -f "$TMP"; exit 1; fi
rm -f "$TMP"
"$SYSTEMCTL" daemon-reload
echo "  ✓ Trang Cài đặt → 'Mạng & máy chủ' (đổi IP, khởi động lại, tắt máy) đã sẵn sàng; nút bật/tắt Truy cập từ xa cũng dùng được."
