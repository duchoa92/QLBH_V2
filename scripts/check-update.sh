#!/usr/bin/env bash
# Read-only comparison between the deployed QLBH build and a GitHub branch.
set -uo pipefail
APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
REPO=""
BRANCH="main"
JSON=0
while [[ $# -gt 0 ]]; do
    case "$1" in
        --repo) REPO="${2:?thiếu URL sau --repo}"; shift 2 ;;
        --branch) BRANCH="${2:?thiếu nhánh sau --branch}"; shift 2 ;;
        --json) JSON=1; shift ;;
        -h|--help) echo 'Dùng: bash scripts/check-update.sh [--repo URL] [--branch main] [--json]'; exit 0 ;;
        *) echo "Tham số không hợp lệ: $1" >&2; exit 2 ;;
    esac
done

if [[ -z $REPO && -d $APP_DIR/.git ]]; then
    REPO="$(git -C "$APP_DIR" remote get-url origin 2>/dev/null || true)"
fi
if [[ -z $REPO && -f $APP_DIR/release.json ]]; then
    REPO="$(sed -n 's/.*"repository"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' "$APP_DIR/release.json" | head -1)"
    [[ -n $REPO ]] || REPO="$(sed -n 's/.*"repo"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' "$APP_DIR/release.json" | head -1)"
    [[ $BRANCH != main ]] || BRANCH="$(sed -n 's/.*"branch"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' "$APP_DIR/release.json" | head -1)"
    [[ -n $BRANCH ]] || BRANCH=main
fi
if [[ -f $APP_DIR/release.json ]] && grep -Eq '"dirty"[[:space:]]*:[[:space:]]*true' "$APP_DIR/release.json"; then
    echo 'Bản đang chạy được đóng gói từ workspace chưa commit; tạo release từ commit sạch để bật kiểm tra tự động.' >&2
    exit 7
fi
if [[ -z $REPO ]]; then
    echo 'Không có URL GitHub. Nhập Repository trong QLBH Server Manager.' >&2
    exit 3
fi
if ! command -v git >/dev/null 2>&1; then
    echo 'Máy chủ thiếu git.' >&2
    exit 4
fi

LOCAL=""
if [[ -d $APP_DIR/.git ]]; then LOCAL="$(git -C "$APP_DIR" rev-parse HEAD 2>/dev/null || true)"; fi
if [[ -z $LOCAL && -f $APP_DIR/release.json ]]; then
    LOCAL="$(sed -n 's/.*"commit"[[:space:]]*:[[:space:]]*"\([0-9a-fA-F]*\)".*/\1/p' "$APP_DIR/release.json" | head -1)"
fi
if [[ -z $LOCAL ]]; then
    echo 'Thiếu commit hiện tại trong .git hoặc release.json; không thể so sánh an toàn.' >&2
    exit 5
fi

REMOTE="$(git ls-remote "$REPO" "refs/heads/$BRANCH" 2>/dev/null | awk 'NR==1 {print $1}')"
if [[ ! $REMOTE =~ ^[0-9a-fA-F]{40,64}$ ]]; then
    echo "Không đọc được nhánh $BRANCH trên GitHub. Kiểm tra URL, mạng và quyền Deploy Key." >&2
    exit 6
fi

AVAILABLE=0
[[ ${LOCAL,,} == ${REMOTE,,} ]] || AVAILABLE=1
if [[ $JSON -eq 1 ]]; then
    printf '{"available":%s,"branch":"%s","local_commit":"%s","remote_commit":"%s"}\n' \
        "$([[ $AVAILABLE -eq 1 ]] && echo true || echo false)" "$BRANCH" "$LOCAL" "$REMOTE"
else
    printf 'UPDATE_AVAILABLE=%s\nBRANCH=%s\nLOCAL_COMMIT=%s\nREMOTE_COMMIT=%s\n' "$AVAILABLE" "$BRANCH" "$LOCAL" "$REMOTE"
    if [[ $AVAILABLE -eq 1 ]]; then echo 'Có phiên bản mới trên GitHub.'; else echo 'QLBH đang ở commit mới nhất.'; fi
fi
