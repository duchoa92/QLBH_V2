#!/usr/bin/env bash
# Bật / tắt "Truy cập từ xa" (Tailscale Funnel) theo yêu cầu từ trang Cài đặt -> Mạng & máy chủ (Ubuntu).
# Website (www-data) KHÔNG chạy được lệnh root: nó chỉ ghi file /var/lib/qlbh/inbox/remote-access.req (action=enable|disable)
# rồi khởi động dịch vụ qlbh-remote-access (sudoers cho phép đúng một lệnh). Dịch vụ chạy bản script thuộc root này,
# tự kiểm tra lại giá trị, và ghi kết quả vào /var/lib/qlbh/remote-access.json cho trang đọc.
#   state: working | needs_login | needs_approval | ok | off | error
set -u
STATE_DIR=/var/lib/qlbh
REQ="$STATE_DIR/inbox/remote-access.req"
OUT="$STATE_DIR/remote-access.json"
TARGET="https+insecure://127.0.0.1:443"   # nginx của QLBH (chứng chỉ nội bộ nên dùng https+insecure)
URL_RE='https://[A-Za-z0-9./_?=&%-]+'

[[ ${1:-} == "--apply-request" ]] || { echo "Dùng: $0 --apply-request (do dịch vụ qlbh-remote-access gọi)" >&2; exit 2; }
[[ $EUID -eq 0 ]] || { echo "Cần quyền root." >&2; exit 1; }

write_status() { # state message [auth_url] [approve_url] [url]
    local tmp; tmp="$(mktemp "$STATE_DIR/.remote.XXXXXX")"
    local msg="${2//\\/ }"; msg="${msg//\"/\'}"; msg="$(printf '%s' "$msg" | tr -d '\r\n\t' | cut -c1-300)"
    printf '{"state":"%s","message":"%s","auth_url":"%s","approve_url":"%s","url":"%s","time":%s}\n' \
        "$1" "$msg" "${3:-}" "${4:-}" "${5:-}" "$(date +%s)" > "$tmp"
    chmod 644 "$tmp"; mv -f "$tmp" "$OUT"
}

# Đọc yêu cầu rồi xóa ngay; chỉ nhận đúng 'action=enable' hoặc 'action=disable' từ một tệp thường (không phải liên kết).
[[ -f $REQ && ! -L $REQ ]] || { echo "Không có yêu cầu."; exit 0; }
ACTION="$(head -c 64 "$REQ" | sed -n 's/^action=\(enable\|disable\)$/\1/p' | head -n1)"
rm -f "$REQ"
[[ -n $ACTION ]] || { write_status error "Yêu cầu không hợp lệ."; exit 1; }

safe_url() { grep -oE "$URL_RE" | head -n1; }
last_line() { tr -d '\r' | grep -v '^\s*$' | tail -n1 | tr -cd '[:print:]' | cut -c1-200; }

if [[ $ACTION == disable ]]; then
    write_status working "Đang tắt truy cập từ xa..."
    if command -v tailscale >/dev/null 2>&1; then
        timeout 30 tailscale funnel reset >/dev/null 2>&1 || timeout 30 tailscale serve reset >/dev/null 2>&1 || true
    fi
    write_status off "Đã tắt truy cập từ xa."
    exit 0
fi

# ---- enable ----
write_status working "Đang chuẩn bị Tailscale..."
if ! command -v tailscale >/dev/null 2>&1; then
    write_status working "Đang cài Tailscale (cần Internet, vài phút)..."
    if ! (curl -fsSL --max-time 120 https://tailscale.com/install.sh | timeout 400 sh) >/dev/null 2>&1 || ! command -v tailscale >/dev/null 2>&1; then
        write_status error "Không cài được Tailscale. Kiểm tra máy chủ có Internet, hoặc cài tay theo https://tailscale.com/download/linux"
        exit 1
    fi
fi
systemctl enable --now tailscaled >/dev/null 2>&1 || true
for _ in 1 2 3 4 5 6 7 8; do tailscale status >/dev/null 2>&1 && break; tailscale status --json >/dev/null 2>&1 && break; sleep 1; done

backend() { tailscale status --json 2>/dev/null | grep -oE '"BackendState": *"[A-Za-z]+"' | head -n1 | sed 's/.*: *"\(.*\)"/\1/'; }

if [[ "$(backend)" != "Running" ]]; then
    write_status working "Đang kết nối Tailscale..."
    UP_OUT="$(timeout 25 tailscale up --timeout=20s 2>&1 || true)"
    AUTH="$(printf '%s' "$UP_OUT" | grep -oE 'https://login\.tailscale\.com/[A-Za-z0-9/_-]+' | head -n1)"
    [[ -n $AUTH ]] || AUTH="$(tailscale status --json 2>/dev/null | grep -oE '"AuthURL": *"https://[^"]+"' | head -n1 | sed 's/.*: *"\(.*\)"/\1/' | safe_url)"
    if [[ "$(backend)" != "Running" ]]; then
        if [[ -n $AUTH ]]; then
            write_status needs_login "Cần đăng nhập Tailscale một lần: mở liên kết bên dưới (đăng nhập bằng Google/Microsoft...), rồi quay lại bấm Bật lần nữa." "$AUTH"
        else
            write_status error "Tailscale chưa kết nối: $(printf '%s' "$UP_OUT" | last_line)"
        fi
        exit 0
    fi
fi

write_status working "Đang bật Funnel..."
FN_OUT="$(timeout 40 tailscale funnel --bg "$TARGET" 2>&1)"; FN_CODE=$?
APPROVE="$(printf '%s' "$FN_OUT" | grep -oE 'https://login\.tailscale\.com/[A-Za-z0-9/_?=&.-]+' | head -n1)"
if [[ -n $APPROVE ]] && ! printf '%s' "$FN_OUT" | grep -qi 'Available on the internet'; then
    write_status needs_approval "Tailscale cần bạn cho phép Funnel một lần: mở liên kết bên dưới, duyệt, rồi quay lại bấm Bật lần nữa." "" "$APPROVE"
    exit 0
fi

FN_STATUS="$(timeout 15 tailscale funnel status 2>&1 || true)"
PUBLIC="$(printf '%s\n%s' "$FN_STATUS" "$FN_OUT" | grep -oE 'https://[a-zA-Z0-9.-]+\.ts\.net' | head -n1)"
if [[ $FN_CODE -eq 0 && -n $PUBLIC ]]; then
    write_status ok "Đã bật truy cập từ xa." "" "" "$PUBLIC"
else
    write_status error "Không bật được Funnel. Trong Tailscale Admin Console hãy bật MagicDNS và HTTPS Certificates, rồi thử lại. ($(printf '%s' "$FN_OUT" | last_line))"
    exit 1
fi
