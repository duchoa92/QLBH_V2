#!/usr/bin/env bash
# Tạo thư mục sao lưu do quản trị viên chọn trên web và cấp quyền cho website (Ubuntu). Chạy bằng root qua dịch vụ qlbh-backup-dir.
# Website (www-data) chỉ ghi file /var/lib/qlbh/inbox/backup-dir.req (path=/duong/dan); script này tự kiểm tra lại mọi thứ.
#   - Chỉ nhận đường dẫn tuyệt đối trong các gốc an toàn (/mnt /media /srv /home /data /backup /backups /var/backups /storage).
#   - Không chạm vào thư mục hệ thống hay mã nguồn website; chỉ chown đúng thư mục cuối, không đệ quy.
set -u
STATE_DIR=/var/lib/qlbh
REQ="$STATE_DIR/inbox/backup-dir.req"
OUT="$STATE_DIR/backup-dir.json"
[[ ${1:-} == "--apply-request" ]] || { echo "Dùng: $0 --apply-request" >&2; exit 2; }
[[ $EUID -eq 0 ]] || { echo "Cần quyền root." >&2; exit 1; }

write_status() { # state message path
    local tmp; tmp="$(mktemp "$STATE_DIR/.bkdir.XXXXXX")"
    local msg="${2//\\/ }"; msg="${msg//\"/\'}"; msg="$(printf '%s' "$msg" | tr -d '\r\n\t')"
    printf '{"state":"%s","message":"%s","path":"%s","time":%s}\n' "$1" "$msg" "${3:-}" "$(date +%s)" > "$tmp"
    chmod 644 "$tmp"; mv -f "$tmp" "$OUT"
}

[[ -f $REQ && ! -L $REQ ]] || exit 0
RAW="$(head -c 600 "$REQ" | sed -n 's/^path=\(.*\)$/\1/p' | head -n1)"
rm -f "$REQ"
if [[ ! $RAW =~ ^/[A-Za-z0-9._@+/-]+$ ]] || [[ $RAW == *..* ]]; then
    write_status error "Đường dẫn không hợp lệ (chỉ dùng chữ, số và . _ @ + - /, không có khoảng trắng)." ""; exit 1
fi
TARGET="$(realpath -m -- "$RAW")"

ok_root=0
for root in /mnt /media /srv /home /data /backup /backups /var/backups /storage; do
    [[ $TARGET == "$root" ]] && continue                      # không dùng chính thư mục gốc làm nơi sao lưu
    [[ $TARGET == "$root"/* ]] && ok_root=1
done
APP_DIR="$(cat /etc/qlbh/app_dir 2>/dev/null || echo /var/www/qlbh)"
if [[ $ok_root -ne 1 ]]; then
    write_status error "Chỉ được tạo thư mục sao lưu trong /mnt, /media, /srv, /home, /data, /backup(s), /var/backups. Hãy chọn đường dẫn khác." "$TARGET"; exit 1
fi
if [[ $TARGET == "$APP_DIR" || $TARGET == "$APP_DIR"/* ]]; then
    write_status error "Không đặt sao lưu trong thư mục mã nguồn website." "$TARGET"; exit 1
fi

WEB_USER="$(stat -c %U "$APP_DIR/storage" 2>/dev/null || echo www-data)"
WEB_GROUP="$(stat -c %G "$APP_DIR/storage" 2>/dev/null || echo www-data)"
[[ $WEB_USER != root ]] || { WEB_USER=www-data; WEB_GROUP=www-data; }

if ! mkdir -p -- "$TARGET"; then write_status error "Không tạo được thư mục (ổ đĩa chỉ đọc hoặc chưa gắn?)." "$TARGET"; exit 1; fi
chown "$WEB_USER:$WEB_GROUP" -- "$TARGET" && chmod 775 -- "$TARGET" || { write_status error "Không cấp được quyền cho website." "$TARGET"; exit 1; }

NOTE=""
[[ "$(findmnt -n -o TARGET --target "$TARGET" 2>/dev/null)" == "/" ]] && NOTE=" Lưu ý: thư mục này đang nằm cùng ổ hệ thống; nên chọn ổ đĩa riêng để an toàn hơn."
write_status ok "Đã tạo thư mục và cấp quyền.$NOTE" "$TARGET"
