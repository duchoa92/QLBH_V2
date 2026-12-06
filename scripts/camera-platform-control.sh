#!/usr/bin/env bash
# Điều khiển nền tảng camera (MediaMTX + Camera Intelligence: nhận diện khuôn mặt, đếm lượt khách) trên Ubuntu/Docker.
# Bản này được scripts/install-camera-helper.sh chép sang /usr/local/sbin/qlbh-camera-platform (thuộc root, www-data không sửa được).
# Trang Cài đặt của website (www-data) gọi bằng: sudo -n /usr/local/sbin/qlbh-camera-platform <start|stop|restart|refresh|status|build>
#
#   start    dựng lại cấu hình MediaMTX và chạy 2 container (idempotent)
#   stop     dừng 2 container; Docker KHÔNG tự bật lại khi khởi động máy (restart=unless-stopped)
#   restart  dựng lại cấu hình rồi khởi động lại 2 container (chỉ khi đang chạy)
#   refresh  dựng lại mediamtx.yml và khởi động lại MediaMTX nếu đang chạy
#   status   in running | stopped | not-installed
#   build    (khi cài/cập nhật) dựng image, tải model AI, dọn container của bản cài cũ
#
# Mã thoát: 0 = ổn, 2 = chưa cài (thiếu Docker/image), 3 = chưa có config.yaml.
set -euo pipefail

ACTION="${1:-}"
APP_DIR="$(cat /etc/qlbh/app_dir 2>/dev/null || true)"
IMAGE="qlbh-camera-intelligence:local"
COMPOSE_DIR="/etc/qlbh/camera-platform"
COMPOSE_FILE="$COMPOSE_DIR/docker-compose.yml"
PROJECT="qlbh-camera"
SSL_DIR="/etc/ssl/qlbh"

[[ $EUID -eq 0 ]] || { echo "Cần quyền root." >&2; exit 1; }
[[ -n $APP_DIR && -d $APP_DIR/camera-intelligence ]] || { echo "Không thấy thư mục QLBH (thiếu /etc/qlbh/app_dir)." >&2; exit 2; }
command -v docker >/dev/null 2>&1 || { echo "Chưa cài Docker." >&2; exit 2; }
docker compose version >/dev/null 2>&1 || { echo "Chưa cài Docker Compose v2." >&2; exit 2; }

CONFIG="$APP_DIR/camera-intelligence/config.yaml"
MODELS="$APP_DIR/camera-intelligence/models"
MEDIA_CONF="$APP_DIR/deploy/camera-platform/mediamtx.yml"

compose() { docker compose -p "$PROJECT" -f "$COMPOSE_FILE" "$@"; }
image_exists() { docker image inspect "$IMAGE" >/dev/null 2>&1; }
any_running() { [[ -n "$(docker ps -q --filter "label=com.docker.compose.project=$PROJECT" 2>/dev/null)" ]]; }

# File compose thuộc root, tạo lại mỗi lần chạy với đường dẫn tuyệt đối: dự án (www-data sửa được) không quyết định
# container nào được chạy hay thư mục nào được mount.
write_compose() {
    install -d -m 755 -o root -g root "$COMPOSE_DIR"
    local tls_volume=""
    [[ -f $SSL_DIR/server.crt && -f $SSL_DIR/server.key ]] && tls_volume="      - ${SSL_DIR}:${SSL_DIR}:ro"
    cat > "$COMPOSE_FILE" <<YAML
name: ${PROJECT}
services:
  mediamtx:
    image: bluenviron/mediamtx:1.16.1
    restart: unless-stopped
    network_mode: host
    volumes:
      - ${MEDIA_CONF}:/mediamtx.yml:ro
${tls_volume}
  intelligence:
    image: ${IMAGE}
    restart: unless-stopped
    network_mode: host
    volumes:
      - ${CONFIG}:/config/config.yaml:ro
      - ${MODELS}:/config/models:ro
    depends_on:
      - mediamtx
YAML
}

# config.yaml KHÔNG nằm trong Git (chứa địa chỉ/mật khẩu camera) và có thể mất sau khi đổi kho/đồng bộ lại mã nguồn.
# Nếu thiếu thì dựng lại từ Cài đặt trong database (artisan camera-intelligence:configure), chạy bằng user web để đúng chủ file.
ensure_config() {
    [[ -f $CONFIG ]] && return 0
    local php_bin web_user
    php_bin="$(command -v php || true)"
    web_user="$(stat -c %U "$APP_DIR/storage" 2>/dev/null || true)"
    [[ -z $web_user || $web_user == root || $web_user == UNKNOWN ]] && web_user="www-data"
    if [[ -n $php_bin && -f $APP_DIR/artisan ]] && id "$web_user" >/dev/null 2>&1; then
        echo "Chưa có $CONFIG - đang tạo lại từ Cài đặt (camera-intelligence:configure)..." >&2
        (cd "$APP_DIR" && runuser -u "$web_user" -- "$php_bin" artisan camera-intelligence:configure) >&2 || true
    fi
    [[ -f $CONFIG ]]
}

# Tạo mediamtx.yml từ config.yaml bằng chính generator của Windows, chạy trong image (không cần Python trên máy).
gen_mediamtx() {
    ensure_config || { echo "Chưa có $CONFIG. Lưu cấu hình camera trong Cài đặt trước." >&2; exit 3; }
    local tls_args=() cert_mounts=()
    if [[ -f $SSL_DIR/server.crt && -f $SSL_DIR/server.key ]]; then
        cert_mounts=(-v "$SSL_DIR:$SSL_DIR:ro")
        tls_args=(--certificate "$SSL_DIR/server.crt" --private-key "$SSL_DIR/server.key")
    fi
    # mediamtx.yml là file sinh ra, không nằm trong Git. Nếu từng có container mount đường dẫn này khi file chưa tồn tại,
    # Docker tự tạo THƯ MỤC trùng tên -> generator báo "IsADirectoryError". Xóa thư mục rỗng/sai đó để tạo lại thành file.
    if [[ -d $MEDIA_CONF && $MEDIA_CONF == */deploy/camera-platform/mediamtx.yml ]]; then
        echo "$MEDIA_CONF đang là thư mục (do Docker tự tạo) - xóa để tạo lại thành file." >&2
        rm -rf -- "$MEDIA_CONF"
    fi
    local out_dir; out_dir="$(dirname "$MEDIA_CONF")"
    docker run --rm --network none \
        -v "$CONFIG:/qlbh/camera-intelligence/config.yaml:ro" \
        -v "$out_dir:/qlbh/deploy/camera-platform" \
        "${cert_mounts[@]}" \
        --entrypoint python "$IMAGE" tools/generate_mediamtx_config.py \
            --config /qlbh/camera-intelligence/config.yaml \
            --output /qlbh/deploy/camera-platform/mediamtx.yml "${tls_args[@]}"
    chmod 600 "$MEDIA_CONF"
}

ensure_models() {
    mkdir -p "$MODELS"
    # Image có ENTRYPOINT riêng (python -m app.main): phải ghi đè bằng --entrypoint, nếu không "python tools/..." bị
    # hiểu là tham số của app.main ("unrecognized arguments: python tools/fetch_models.py").
    docker run --rm -v "$MODELS:/opt/qlbh-camera-intelligence/models" --entrypoint python "$IMAGE" tools/fetch_models.py
}

remove_legacy_containers() {
    # Bản cài cũ chạy bằng "docker compose up" trong thư mục deploy/camera-platform (project camera-platform).
    local ids; ids="$(docker ps -aq --filter "label=com.docker.compose.project=camera-platform" 2>/dev/null || true)"
    [[ -z $ids ]] || docker rm -f $ids >/dev/null 2>&1 || true
}

case "$ACTION" in
    build)
        docker build -t "$IMAGE" "$APP_DIR/camera-intelligence"
        ensure_models
        remove_legacy_containers
        write_compose
        docker pull bluenviron/mediamtx:1.16.1 >/dev/null 2>&1 || true
        # Container đang chạy bằng image cũ thì chạy lại với image mới.
        if any_running; then gen_mediamtx; compose up -d --force-recreate; fi
        ;;
    start)
        image_exists || { echo "Chưa dựng image camera. Chạy: sudo bash scripts/install-camera-helper.sh" >&2; exit 2; }
        ensure_config || { echo "Chưa có $CONFIG. Lưu cấu hình camera trong Cài đặt trước." >&2; exit 3; }
        remove_legacy_containers
        [[ -f $MODELS/face_detection_yunet_2023mar.onnx && -f $MODELS/face_recognition_sface_2021dec.onnx ]] || ensure_models
        gen_mediamtx
        write_compose
        compose up -d
        ;;
    stop)
        [[ -f $COMPOSE_FILE ]] && compose stop >/dev/null 2>&1 || true
        remove_legacy_containers
        ;;
    restart)
        image_exists || exit 2
        if any_running; then
            gen_mediamtx; write_compose
            compose up -d --force-recreate
        fi
        ;;
    refresh)
        image_exists || exit 2
        gen_mediamtx
        if any_running; then write_compose; compose restart mediamtx; fi
        ;;
    status)
        if ! image_exists; then echo "not-installed"; exit 2; fi
        if any_running; then echo "running"; else echo "stopped"; fi
        ;;
    *)
        echo "Dùng: $0 start|stop|restart|refresh|status|build" >&2
        exit 64
        ;;
esac
