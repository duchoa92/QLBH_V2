#!/usr/bin/env bash
# Chuẩn bị máy chủ Ubuntu 22.04/24.04 cho QLBH. Chạy một lần bằng root, sau đó mở http://<ip-máy-chủ>/setup để hoàn tất.
#
#   sudo bash scripts/install-ubuntu.sh [--php-version 8.4] [--server-name qlbh.local] [--https] [--with-mariadb|--with-mysql] [--db-user admin --db-pass 'matkhau'] [--no-camera] [--no-nginx] [--no-build]
#
#   --db-user / --db-pass: tạo sẵn tài khoản MySQL/MariaDB (quyền với database tên bắt đầu bằng qlbh) để nhập vào trang /setup.
#                          Bỏ --db-pass thì script sẽ hỏi mật khẩu. Không cần --with-mariadb nếu máy đã có MySQL.
#   (Khi chạy trong terminal, script tự hỏi có cố định/đổi IP không, quét mạng, hiện IP dùng được/không dùng được rồi cho nhập IP; --no-static-ip để bỏ qua.)
#   --static-ip [--ip 192.168.x.y/24 --gateway 192.168.x.1 --dns 8.8.8.8,1.1.1.1]: cố định IP máy chủ (mặc định giữ IP hiện tại).
#   --cloudflare-token <TOKEN>: cài Cloudflare Tunnel để truy cập từ internet (HTTPS hợp lệ, không cần mở cổng router).
#   --tailscale [--tailscale-key <KEY>]: cài Tailscale (mạng riêng) để chủ cửa hàng truy cập từ xa an toàn.
#   --rebuild: build lại giao diện ngay trên server (mặc định chỉ build khi chưa có public/build). Cập nhật sau này: sudo bash scripts/update.sh
#   --no-camera: KHÔNG cài Docker / nền tảng camera (mặc định script cài sẵn nhận diện + đếm lượt khách; dịch vụ tự chạy khi Cài đặt bật nhận diện + camera, tự dừng khi tắt).
#   --https: tạo CA nội bộ + chứng chỉ cho IP/tên máy chủ (camera điện thoại bắt buộc HTTPS); CA để tải ở /certs/rootCA.crt
# Script chạy lại nhiều lần vẫn an toàn (không ghi đè .env, không tạo lại database).
set -euo pipefail

SERVER_NAME="_"
PHP_VERSION="8.4"
WITH_MARIADB=0
WITH_MYSQL=0
WITH_CAMERA=1
STATIC_IP=0
NO_STATIC_IP=0
STATIC_ARGS=()
CF_TOKEN=""
WITH_TAILSCALE=0
TS_KEY=""
DB_USER=""
DB_PASS=""
WITH_NGINX=1
WITH_HTTPS=0
BUILD_ASSETS=1
FORCE_BUILD=0
OFFLINE=0
APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
WEB_USER="www-data"

while [[ $# -gt 0 ]]; do
    case "$1" in
        --server-name) SERVER_NAME="${2:?thiếu giá trị cho --server-name}"; shift 2 ;;
        --php-version) PHP_VERSION="${2:?thiếu giá trị cho --php-version}"; shift 2 ;;
        --with-mariadb) WITH_MARIADB=1; shift ;;
        --with-mysql) WITH_MYSQL=1; shift ;;
        --db-user) DB_USER="${2:?thiếu giá trị cho --db-user}"; shift 2 ;;
        --db-pass) DB_PASS="${2:?thiếu giá trị cho --db-pass}"; shift 2 ;;
        --with-camera) WITH_CAMERA=1; shift ;;
        --no-camera) WITH_CAMERA=0; shift ;;
        --static-ip) STATIC_IP=1; shift ;;
        --no-static-ip) NO_STATIC_IP=1; shift ;;
        --ip) STATIC_IP=1; STATIC_ARGS+=(--ip "${2:?thiếu giá trị cho --ip}"); shift 2 ;;
        --gateway) STATIC_ARGS+=(--gateway "${2:?thiếu giá trị cho --gateway}"); shift 2 ;;
        --dns) STATIC_ARGS+=(--dns "${2:?thiếu giá trị cho --dns}"); shift 2 ;;
        --cloudflare-token) CF_TOKEN="${2:?thiếu giá trị cho --cloudflare-token}"; shift 2 ;;
        --tailscale) WITH_TAILSCALE=1; shift ;;
        --tailscale-key) WITH_TAILSCALE=1; TS_KEY="${2:?thiếu giá trị cho --tailscale-key}"; shift 2 ;;
        --https) WITH_HTTPS=1; shift ;;
        --no-nginx) WITH_NGINX=0; shift ;;
        --no-build) BUILD_ASSETS=0; shift ;;
        --offline) OFFLINE=1; BUILD_ASSETS=0; WITH_CAMERA=0; WITH_TAILSCALE=0; shift ;;
        --rebuild) FORCE_BUILD=1; shift ;;
        -h|--help) sed -n '2,18p' "$0"; exit 0 ;;
        *) echo "Tham số không hợp lệ: $1" >&2; exit 2 ;;
    esac
done

if [[ $EUID -ne 0 ]]; then
    echo "Hãy chạy bằng root: sudo bash $0" >&2
    exit 1
fi
if ! grep -qi 'ubuntu' /etc/os-release; then
    echo "Script chỉ hỗ trợ Ubuntu." >&2
    exit 1
fi
if [[ $WITH_MARIADB -eq 1 && $WITH_MYSQL -eq 1 ]]; then
    echo "Chỉ chọn một hệ quản trị: --with-mariadb hoặc --with-mysql." >&2
    exit 2
fi

# Chỉ khởi động đúng máy chủ mà người dùng đã chọn. Với lựa chọn "đã có sẵn",
# ưu tiên server đang hoạt động để không vô tình khởi chạy đồng thời hai engine.
DB_SERVICES=()
if [[ $WITH_MARIADB -eq 1 ]]; then
    DB_SERVICES=(mariadb)
elif [[ $WITH_MYSQL -eq 1 ]]; then
    DB_SERVICES=(mysql)
fi

log() { printf '\n==> %s\n' "$*"; }

# Ubuntu 26.04 ships an enforcing mariadbd AppArmor profile. During a fresh
# system-table initialization it can deny the capabilities used by the helper.
# Temporarily add only those capabilities, then restore the local profile exactly.
initialize_mariadb_datadir() (
    local datadir="$1" profile=/etc/apparmor.d/mariadbd local_rules=/etc/apparmor.d/local/mariadbd backup had_rules=0 init_status=0
    install -d -o mysql -g mysql -m 0750 "$datadir"
    chown mysql:mysql "$datadir"
    if [[ ! -f $profile ]] || ! command -v apparmor_parser >/dev/null 2>&1; then
        mariadb-install-db --user=mysql --datadir="$datadir"
        return
    fi

    install -d -m 0755 /etc/apparmor.d/local
    if [[ -L $local_rules || ( -e $local_rules && ! -f $local_rules ) ]]; then
        echo "Không sửa được AppArmor: $local_rules không phải file thường." >&2
        return 1
    fi
    backup="$(mktemp /run/qlbh-mariadbd-local.XXXXXX)"
    if [[ -f $local_rules ]]; then cp -a "$local_rules" "$backup"; had_rules=1; else : > "$backup"; fi
    restore_mariadb_apparmor() {
        if [[ $had_rules -eq 1 ]]; then cp -a "$backup" "$local_rules"; else rm -f "$local_rules"; fi
        apparmor_parser -r "$profile" || return 1
    }
    cleanup_mariadb_apparmor() {
        local status=$?
        trap - EXIT INT TERM HUP
        restore_mariadb_apparmor || status=1
        [[ $status -ne 0 ]] || rm -f "$backup"
        exit "$status"
    }
    trap cleanup_mariadb_apparmor EXIT INT TERM HUP
    printf '\n# QLBH temporary permissions for system-table initialization\ncapability dac_override,\ncapability setgid,\ncapability setuid,\n' >> "$local_rules"
    if ! apparmor_parser -r "$profile"; then
        restore_mariadb_apparmor || { echo 'Không khôi phục được AppArmor profile sau lỗi nạp policy.' >&2; return 1; }
        trap - EXIT INT TERM HUP
        rm -f "$backup"
        return 1
    fi
    mariadb-install-db --user=mysql --datadir="$datadir" || init_status=$?
    restore_mariadb_apparmor || { echo 'Không khôi phục được AppArmor profile; giữ MariaDB dừng để kiểm tra.' >&2; return 1; }
    trap - EXIT INT TERM HUP
    rm -f "$backup"
    return "$init_status"
)

# Cần internet để tải PHP, thư viện, Docker...
if [[ $OFFLINE -eq 0 ]] && ! getent hosts archive.ubuntu.com >/dev/null 2>&1 || { [[ $OFFLINE -eq 0 ]] && ! (curl -fsS -m 8 -o /dev/null https://archive.ubuntu.com 2>/dev/null || ping -c1 -W3 1.1.1.1 >/dev/null 2>&1); }; then
    echo "CẢNH BÁO: máy chủ chưa ra được internet (hoặc DNS lỗi). Kiểm tra mạng trước khi tải gói." >&2
fi

# IP đã được cố định chưa? (netplan do script tạo, hoặc NetworkManager đang để manual)
ip_is_static() {
    [[ -f /etc/netplan/99-qlbh-static.yaml ]] && return 0
    command -v nmcli >/dev/null 2>&1 || return 1
    local dev con
    dev="$(ip -4 route show default 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="dev"){print $(i+1); exit}}')"
    con="$(nmcli -g GENERAL.CONNECTION device show "$dev" 2>/dev/null)"
    [[ -n $con && "$(nmcli -g ipv4.method con show "$con" 2>/dev/null)" == manual ]]
}

# Chạy trong terminal và chưa chọn --no-static-ip: hỏi có cố định IP không.
if [[ $STATIC_IP -eq 0 && $NO_STATIC_IP -eq 0 && -t 0 ]]; then
    if ip_is_static; then
        echo "IP máy chủ đã được cố định: $(hostname -I | awk '{print $1}')."
        read -r -p "Đổi sang IP khác? (script sẽ hiện IP nào dùng được/không) [y/N]: " ANS_IP
        [[ $ANS_IP =~ ^[YyCc] ]] && STATIC_IP=1
    else
        echo
        echo "Địa chỉ IP hiện tại của máy chủ: $(hostname -I | awk '{print $1}')"
        echo "Cố định IP giúp các máy khác luôn vào được cùng một địa chỉ (nên làm)."
        read -r -p "Cố định IP bây giờ? [Y/n]: " ANS_IP
        [[ -z $ANS_IP || $ANS_IP =~ ^[YyCc] ]] && STATIC_IP=1
    fi
fi

if [[ $STATIC_IP -eq 1 ]]; then
    log "Cố định địa chỉ IP"
    bash "$APP_DIR/scripts/set-static-ip.sh" "${STATIC_ARGS[@]}" || echo "Chưa cố định được IP (xem lỗi ở trên). Chạy riêng sau: sudo bash scripts/set-static-ip.sh" >&2
fi

export DEBIAN_FRONTEND=noninteractive

log "Kiểm tra và cài gói hệ thống"
PHP_PKGS=()
for ext in cli fpm common mbstring xml curl zip gd intl bcmath sqlite3 mysql pgsql; do PHP_PKGS+=("php${PHP_VERSION}-${ext}"); done
if [[ $OFFLINE -eq 1 ]]; then
    missing=()
    for bin in php${PHP_VERSION} git curl unzip rsync openssl cron; do command -v "$bin" >/dev/null 2>&1 || missing+=("$bin"); done
    command -v composer >/dev/null 2>&1 || [[ -f $APP_DIR/composer.phar ]] || missing+=(composer)
    for pkg in "${PHP_PKGS[@]}"; do dpkg-query -W -f='${Status}' "$pkg" 2>/dev/null | grep -q 'install ok installed' || missing+=("$pkg"); done
    [[ $WITH_NGINX -eq 0 ]] || command -v nginx >/dev/null 2>&1 || missing+=(nginx)
    if [[ $WITH_MARIADB -eq 1 ]]; then command -v mariadb >/dev/null 2>&1 || command -v mysql >/dev/null 2>&1 || missing+=(mariadb-server); fi
    if [[ $WITH_MYSQL -eq 1 ]]; then command -v mysql >/dev/null 2>&1 || missing+=(mysql-server); fi
    if ((${#missing[@]})); then
        printf 'Thiếu thành phần trên máy offline: %s\n' "${missing[*]}" >&2
        echo 'Cài các gói Ubuntu cần thiết trước (hoặc dùng chế độ online), rồi chạy lại. Không có bước cài mạng nào được thực hiện ở chế độ offline.' >&2
        exit 20
    fi
    [[ -f vendor/autoload.php ]] || { echo 'Gói offline thiếu vendor/autoload.php. Hãy tạo gói có thư mục vendor/ hoặc dùng chế độ online.' >&2; exit 20; }
    [[ -f public/build/manifest.json ]] || { echo 'Gói offline thiếu public/build/manifest.json. Hãy tạo gói có giao diện đã build.' >&2; exit 20; }
else
    apt-get update -y
    apt-get install -y software-properties-common ca-certificates curl unzip git cron openssl rsync
    if ! apt-cache show "php${PHP_VERSION}-cli" >/dev/null 2>&1; then
        log "Thêm PPA ondrej/php để có PHP ${PHP_VERSION}"
        add-apt-repository -y ppa:ondrej/php
        apt-get update -y
    fi
    apt-get install -y "${PHP_PKGS[@]}"
    if [[ $WITH_NGINX -eq 1 ]]; then apt-get install -y nginx; fi
    if [[ $WITH_MARIADB -eq 1 ]]; then apt-get install -y mariadb-server; fi
    if [[ $WITH_MYSQL -eq 1 ]]; then apt-get install -y mysql-server; fi
fi
systemctl enable --now cron

# Dùng đúng PHP đã chọn cho dòng lệnh (artisan, composer, cron).
PHP_BIN="/usr/bin/php${PHP_VERSION}"
update-alternatives --set php "$PHP_BIN" >/dev/null 2>&1 || true
PHP_FPM_SERVICE="php${PHP_VERSION}-fpm"
log "PHP: $("$PHP_BIN" -r 'echo PHP_VERSION;')"

COMPOSER_BIN="$(command -v composer 2>/dev/null || true)"
if [[ -z $COMPOSER_BIN && -f $APP_DIR/composer.phar ]]; then COMPOSER_BIN="$APP_DIR/composer.phar"; fi
if [[ -z $COMPOSER_BIN ]]; then
    [[ $OFFLINE -eq 0 ]] || { echo 'Gói offline thiếu composer.phar và máy chưa cài Composer. Hãy tạo lại gói Ubuntu đầy đủ.' >&2; exit 20; }
    log "Cài Composer"
    EXPECTED="$(curl -fsSL https://composer.github.io/installer.sig)"
    "$PHP_BIN" -r "copy('https://getcomposer.org/installer', '/tmp/composer-setup.php');"
    ACTUAL="$("$PHP_BIN" -r "echo hash_file('sha384', '/tmp/composer-setup.php');")"
    if [[ "$EXPECTED" != "$ACTUAL" ]]; then echo "Composer installer không hợp lệ." >&2; rm -f /tmp/composer-setup.php; exit 1; fi
    "$PHP_BIN" /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer
    rm -f /tmp/composer-setup.php
    COMPOSER_BIN="$(command -v composer)"
fi

cd "$APP_DIR"

log "Cài thư viện PHP"
if [[ $OFFLINE -eq 1 ]]; then
    COMPOSER_ALLOW_SUPERUSER=1 "$PHP_BIN" "$COMPOSER_BIN" dump-autoload --no-dev --optimize --no-interaction
    "$PHP_BIN" artisan package:discover --ansi
else
    COMPOSER_ALLOW_SUPERUSER=1 "$PHP_BIN" "$COMPOSER_BIN" install --no-dev --optimize-autoloader --no-interaction
fi

if [[ ! -f .env ]]; then
    log "Tạo .env"
    if [[ -f .env.example ]]; then cp .env.example .env; else touch .env; fi
    # Máy chủ thật: tắt debug. (public/setup.php vẫn tự bật chế độ an toàn trong lúc cài đặt.)
    sed -i -E 's/^APP_ENV=.*/APP_ENV=production/; s/^APP_DEBUG=.*/APP_DEBUG=false/' .env
fi
if ! grep -qE '^APP_KEY=base64:' .env; then
    log "Sinh APP_KEY"
    "$PHP_BIN" artisan key:generate --force --no-interaction
fi

if [[ $BUILD_ASSETS -eq 1 && ( $FORCE_BUILD -eq 1 || ! -d public/build ) && -f package.json ]]; then
    log "Build giao diện (cần Node.js)"
    if ! command -v npm >/dev/null 2>&1; then
        [[ $OFFLINE -eq 0 ]] || { echo 'Không có npm để build giao diện offline. Hãy kèm public/build/manifest.json hoặc cài Node.js trước.' >&2; exit 20; }
        curl -fsSL https://deb.nodesource.com/setup_22.x | bash -
        apt-get install -y nodejs
    fi
    if [[ -f package-lock.json ]]; then npm ci --no-audit --no-fund; else npm install --no-audit --no-fund; fi
    npm run build
fi

log "Phân quyền cho user ${WEB_USER}"
mkdir -p storage/app/public storage/framework/{cache/data,sessions,views} storage/logs bootstrap/cache database
chown -R "$WEB_USER":"$WEB_USER" storage bootstrap/cache database .env
chmod -R u+rwX,g+rwX storage bootstrap/cache database
chmod 640 .env
# Thư mục public thuộc root (do clone bằng sudo) nên www-data không tạo được liên kết: tạo bằng root rồi trao quyền.
if [[ ! -e public/storage && ! -L public/storage ]]; then
    "$PHP_BIN" artisan storage:link --no-interaction && chown -h "$WEB_USER":"$WEB_USER" public/storage || true
fi

log "Cài lịch chạy nền (cron, Laravel scheduler mỗi phút)"
WEB_USER="$WEB_USER" PHP_BIN="$PHP_BIN" bash "$APP_DIR/scripts/install-ubuntu-scheduler.sh" || echo "Lịch chạy nền chưa hoạt động: xem lỗi ở trên rồi chạy lại sudo bash scripts/install-ubuntu-scheduler.sh" >&2

IP="$(hostname -I 2>/dev/null | awk '{print $1}')"
SCHEME="http"

if [[ $WITH_NGINX -eq 1 ]]; then
    log "Cấu hình nginx"
    SSL_DIR=/etc/ssl/qlbh
    if [[ $WITH_HTTPS -eq 1 ]]; then
        SCHEME="https"
        mkdir -p "$SSL_DIR" "$APP_DIR/public/certs"
        if [[ ! -f $SSL_DIR/rootCA.key ]]; then
            log "Tạo CA nội bộ (hiệu lực 10 năm)"
            openssl genrsa -out "$SSL_DIR/rootCA.key" 4096
            openssl req -x509 -new -nodes -key "$SSL_DIR/rootCA.key" -sha256 -days 3650 -subj "/CN=QLBH Local CA" -out "$SSL_DIR/rootCA.crt"
        fi
        # iOS chỉ chấp nhận chứng chỉ máy chủ hiệu lực tối đa 825 ngày; cấp lại khi chạy script lần sau.
        SAN="IP:${IP:-127.0.0.1},IP:127.0.0.1,DNS:localhost"
        [[ "$SERVER_NAME" != "_" ]] && SAN="${SAN},DNS:${SERVER_NAME}"
        if [[ ! -f $SSL_DIR/server.crt || "$(cat "$SSL_DIR/san.txt" 2>/dev/null)" != "$SAN" ]]; then
            log "Cấp chứng chỉ máy chủ cho: $SAN"
            openssl genrsa -out "$SSL_DIR/server.key" 2048
            openssl req -new -key "$SSL_DIR/server.key" -subj "/CN=${SERVER_NAME/_/${IP:-localhost}}" -out "$SSL_DIR/server.csr"
            printf 'subjectAltName=%s\nbasicConstraints=CA:FALSE\nkeyUsage=digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\n' "$SAN" > "$SSL_DIR/server.ext"
            openssl x509 -req -in "$SSL_DIR/server.csr" -CA "$SSL_DIR/rootCA.crt" -CAkey "$SSL_DIR/rootCA.key" -CAcreateserial \
                -out "$SSL_DIR/server.crt" -days 825 -sha256 -extfile "$SSL_DIR/server.ext"
            printf '%s' "$SAN" > "$SSL_DIR/san.txt"
        fi
        chmod 600 "$SSL_DIR"/*.key
        cp "$SSL_DIR/rootCA.crt" "$APP_DIR/public/certs/rootCA.crt"
        chown "$WEB_USER":"$WEB_USER" "$APP_DIR/public/certs/rootCA.crt"
    fi

    # Giống public/.htaccess: mọi yêu cầu không phải file thật đều đi qua setup.php (nó nạp index.php sau khi kiểm tra cài đặt).
    APP_BLOCK="    root ${APP_DIR}/public;
    index setup.php index.php;
    client_max_body_size 512M;
    location / { try_files \$uri \$uri/ /setup.php?\$query_string; }
    location ~ \.php\$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php${PHP_VERSION}-fpm.sock;
        fastcgi_read_timeout 600;
    }
    location ~ /\.(?!well-known).* { deny all; }
    location = /service-worker.js { add_header Cache-Control \"no-cache\"; try_files \$uri =404; }"

    SITE=/etc/nginx/sites-available/qlbh
    if [[ $WITH_HTTPS -eq 1 ]]; then
        cat > "$SITE" <<NGINX
server {
    listen 80;
    server_name ${SERVER_NAME};
    # Cho phép tải chứng chỉ gốc qua HTTP để điện thoại cài đặt lần đầu.
    location = /certs/rootCA.crt { root ${APP_DIR}/public; }
    location / { return 301 https://\$host\$request_uri; }
}
server {
    listen 443 ssl http2;
    server_name ${SERVER_NAME};
    ssl_certificate ${SSL_DIR}/server.crt;
    ssl_certificate_key ${SSL_DIR}/server.key;
${APP_BLOCK}
}
NGINX
    else
        cat > "$SITE" <<NGINX
server {
    listen 80;
    server_name ${SERVER_NAME};
${APP_BLOCK}
}
NGINX
    fi
    ln -sf "$SITE" /etc/nginx/sites-enabled/qlbh
    rm -f /etc/nginx/sites-enabled/default
    nginx -t
    systemctl enable --now "$PHP_FPM_SERVICE" nginx
    systemctl reload nginx
    systemctl restart "$PHP_FPM_SERVICE"
    if command -v ufw >/dev/null 2>&1 && ufw status | grep -q "Status: active"; then
        ufw allow 80/tcp >/dev/null; ufw allow 443/tcp >/dev/null
    fi
fi

if [[ $WITH_MARIADB -eq 1 || $WITH_MYSQL -eq 1 || -n $DB_USER ]]; then
    log "Tạo tài khoản database cho trang setup"
    install -d -o mysql -g mysql -m 0755 /run/mysqld 2>/dev/null || true
    if [[ ${#DB_SERVICES[@]} -eq 0 ]]; then
        for candidate in mariadb mysql; do
            if systemctl is-active --quiet "$candidate" 2>/dev/null; then DB_SERVICES+=("$candidate"); fi
        done
        if [[ ${#DB_SERVICES[@]} -eq 0 ]]; then
            for candidate in mariadb mysql; do
                if systemctl list-unit-files "${candidate}.service" 2>/dev/null | grep -q "^${candidate}.service"; then DB_SERVICES+=("$candidate"); fi
            done
        fi
    fi
    if [[ $WITH_MARIADB -eq 1 && ! -x /etc/mysql/debian-start ]] && systemctl list-unit-files mariadb.service 2>/dev/null | grep -q '^mariadb.service'; then
        mkdir -p /run/systemd/system/mariadb.service.d
        printf '[Service]\nExecStartPost=\nExecStartPost=/bin/rm -f /run/mysqld/wsrep-start-position /run/mysqld/wsrep-new-cluster\n' > /run/systemd/system/mariadb.service.d/qlbh-missing-debian-start.conf
        echo "Thiếu /etc/mysql/debian-start; đã bỏ hook hậu khởi động bị thiếu cho phiên hiện tại."
    fi
    if [[ $WITH_MARIADB -eq 1 ]]; then
        DB_DATADIR="$(mariadbd --print-defaults 2>/dev/null | sed -n 's/.* --datadir=\([^ ]*\).*/\1/p' | tail -1)"
        [[ -n $DB_DATADIR ]] || DB_DATADIR=/var/lib/mysql
        if [[ -d $DB_DATADIR && ( ! -d $DB_DATADIR/mysql || -z $(find "$DB_DATADIR/mysql" -maxdepth 1 -type f -name 'db.*' -print -quit) ) ]]; then
            echo "Thiếu bảng hệ thống MariaDB mysql.db trong $DB_DATADIR; giữ bản cũ rồi khởi tạo lại bảng hệ thống."
            if [[ -d $DB_DATADIR/mysql ]]; then
                mv "$DB_DATADIR/mysql" "$DB_DATADIR/.qlbh-mariadb-system-backup-$(date +%Y%m%d%H%M%S)"
            fi
            initialize_mariadb_datadir "$DB_DATADIR"
            chown -R mysql:mysql "$DB_DATADIR/mysql"
        fi
    fi
    db_started=0
    for svc in "${DB_SERVICES[@]}"; do
        if systemctl list-unit-files "${svc}.service" 2>/dev/null | grep -q "^${svc}.service"; then
            systemctl daemon-reload >/dev/null 2>&1 || true
            if systemctl enable --now "$svc" >/dev/null 2>&1; then
                for attempt in {1..45}; do
                    mysqladmin ping --protocol=socket --silent >/dev/null 2>&1 && { db_started=1; break; }
                    sleep 1
                done
                [[ $db_started -eq 1 ]] && break
            fi
        fi
    done
    if [[ $db_started -ne 1 ]]; then
        echo "Không kết nối được database đã chọn (${DB_SERVICES[*]:-không tìm thấy service}). Nếu chọn 'Đã có sẵn', hãy cài và khởi động đúng máy chủ database trước. Kiểm tra: systemctl status mariadb mysql" >&2
        exit 21
    fi
    CRED_FILE=/root/qlbh-db-credentials.txt

    if [[ -n $DB_USER ]]; then
        if [[ ! $DB_USER =~ ^[A-Za-z0-9_]{1,32}$ ]]; then
            echo "--db-user chỉ gồm chữ, số, gạch dưới (tối đa 32 ký tự)." >&2; exit 2
        fi
        if [[ -z $DB_PASS && -f $CRED_FILE ]]; then
            DB_PASS="$(sed -n 's/^Mật khẩu: //p' "$CRED_FILE" | head -1)"
            [[ -n $DB_PASS ]] && echo "Dùng lại mật khẩu database đã lưu từ lần cài trước."
        fi
        if [[ -z $DB_PASS && -t 0 ]]; then
            read -r -s -p "Nhập mật khẩu cho tài khoản database '${DB_USER}': " DB_PASS; echo
            read -r -s -p "Nhập lại mật khẩu: " DB_PASS2; echo
            [[ $DB_PASS == "$DB_PASS2" ]] || { echo "Mật khẩu không khớp." >&2; exit 2; }
        fi
        if [[ -z $DB_PASS ]]; then
            DB_PASS="$(openssl rand -hex 16)"
            echo "Không có mật khẩu được truyền vào phiên không tương tác; đã tạo mật khẩu database mới và lưu trong ${CRED_FILE}."
        fi
    elif [[ ! -f $CRED_FILE ]]; then
        DB_USER="qlbh"
        DB_PASS="$(openssl rand -base64 24 | tr -d '/+=' | cut -c1-24)"
    fi

    if [[ -n $DB_USER ]]; then
        SQL_PASS="${DB_PASS//\\/\\\\}"; SQL_PASS="${SQL_PASS//\'/\\\'}"
        # Quyền tạo database có tên bắt đầu bằng qlbh (trang setup sẽ tự tạo database).
        mysql -e "CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${SQL_PASS}'; CREATE USER IF NOT EXISTS '${DB_USER}'@'127.0.0.1' IDENTIFIED BY '${SQL_PASS}'; ALTER USER '${DB_USER}'@'localhost' IDENTIFIED BY '${SQL_PASS}'; ALTER USER '${DB_USER}'@'127.0.0.1' IDENTIFIED BY '${SQL_PASS}'; GRANT ALL PRIVILEGES ON \`qlbh%\`.* TO '${DB_USER}'@'localhost'; GRANT ALL PRIVILEGES ON \`qlbh%\`.* TO '${DB_USER}'@'127.0.0.1'; FLUSH PRIVILEGES;"
        umask 077
        printf 'Host: 127.0.0.1\nCổng: 3306\nNgười dùng: %s\nMật khẩu: %s\nTên database: qlbh (hoặc tên bắt đầu bằng qlbh)\n' "$DB_USER" "$DB_PASS" > "$CRED_FILE"
        # Ghi tạm vào .env để trang /setup tự điền sẵn (trang xóa 2 dòng này sau khi cài xong).
        if [[ -f "$APP_DIR/.env" ]]; then
            ENV_TMP="$(mktemp)"
            grep -vE '^(SETUP_DB_USERNAME|SETUP_DB_PASSWORD)=' "$APP_DIR/.env" > "$ENV_TMP" || true
            ENV_PASS="${DB_PASS//\\/\\\\}"; ENV_PASS="${ENV_PASS//\"/\\\"}"
            printf 'SETUP_DB_USERNAME="%s"\nSETUP_DB_PASSWORD="%s"\n' "$DB_USER" "$ENV_PASS" >> "$ENV_TMP"
            cat "$ENV_TMP" > "$APP_DIR/.env"   # ghi đè nội dung, giữ nguyên chủ sở hữu và quyền của .env
            rm -f "$ENV_TMP"
        fi
    fi
    echo "Thông tin kết nối database lưu ở ${CRED_FILE}"
fi

log "Giám sát ổ đĩa (cảnh báo gần đầy / lỗi ổ đĩa)"
apt-get install -y smartmontools || echo "Không cài được smartmontools: vẫn cảnh báo được dung lượng, nhưng không đọc được SMART." >&2
cat > /etc/cron.d/qlbh-disk-health <<CRON
# QLBH: kiểm tra sức khỏe ổ đĩa mỗi 15 phút, kết quả hiển thị trên website
*/15 * * * * root /bin/bash ${APP_DIR}/scripts/disk-health.sh >/dev/null 2>&1
CRON
chmod 644 /etc/cron.d/qlbh-disk-health
bash "$APP_DIR/scripts/disk-health.sh" || true

if [[ $WITH_CAMERA -eq 1 ]]; then
    log "Nền tảng camera: đếm lượt khách + nhận diện khuôn mặt (Docker)"
    if [[ ! -d $APP_DIR/camera-intelligence || ! -f $APP_DIR/scripts/install-camera-helper.sh ]]; then
        echo "Không thấy camera-intelligence trong dự án, bỏ qua bước camera." >&2
    else
        # Cài Docker, dựng image, tải model AI và cho phép trang Cài đặt tự BẬT/TẮT dịch vụ.
        # Dịch vụ chỉ chạy khi bật "Nhận diện khuôn mặt" + "Camera cửa" và có camera RTSP; tắt nhận diện thì tự dừng.
        WEB_USER="$WEB_USER" PHP_BIN="$PHP_BIN" bash "$APP_DIR/scripts/install-camera-helper.sh" \
            || echo "Chưa cài xong nền tảng camera (xem lỗi ở trên). Chạy lại: sudo bash scripts/install-camera-helper.sh" >&2
    fi
fi

if ls /sys/class/power_supply/BAT* >/dev/null 2>&1; then
    log "Máy xách tay: không tự ngủ khi gập màn hình (để website luôn chạy)"
    mkdir -p /etc/systemd/logind.conf.d
    cat > /etc/systemd/logind.conf.d/qlbh-laptop.conf <<'LOGIND'
[Login]
HandleLidSwitch=ignore
HandleLidSwitchExternalPower=ignore
HandleLidSwitchDocked=ignore
IdleAction=ignore
LOGIND
    systemctl mask sleep.target suspend.target hibernate.target hybrid-sleep.target >/dev/null 2>&1 || true
    systemctl kill -s HUP systemd-logind >/dev/null 2>&1 || true
    echo "  ✓ Đã tắt ngủ/ngủ đông và bỏ qua thao tác gập màn hình. Nên cắm sạc thường xuyên."
fi

if [[ -n $CF_TOKEN ]]; then
    log "Truy cập từ internet qua Cloudflare Tunnel"
    if ! command -v cloudflared >/dev/null 2>&1; then
        mkdir -p --mode=0755 /usr/share/keyrings
        if curl -fsSL https://pkg.cloudflare.com/cloudflare-main.gpg -o /usr/share/keyrings/cloudflare-main.gpg 2>/dev/null; then
            echo 'deb [signed-by=/usr/share/keyrings/cloudflare-main.gpg] https://pkg.cloudflare.com/cloudflared any main' > /etc/apt/sources.list.d/cloudflared.list
            apt-get update && apt-get install -y cloudflared || true
        fi
        if ! command -v cloudflared >/dev/null 2>&1; then
            ARCH="$(dpkg --print-architecture)"
            curl -fsSL "https://github.com/cloudflare/cloudflared/releases/latest/download/cloudflared-linux-${ARCH}.deb" -o /tmp/cloudflared.deb && dpkg -i /tmp/cloudflared.deb || true
        fi
    fi
    if command -v cloudflared >/dev/null 2>&1; then
        cloudflared service uninstall >/dev/null 2>&1 || true
        cloudflared service install "$CF_TOKEN" && systemctl enable --now cloudflared >/dev/null 2>&1
        echo "  ✓ Cloudflare Tunnel đã cài và tự chạy khi bật máy."
        echo "    Trên trang Cloudflare Zero Trust → Networks → Tunnels → tunnel này → Public hostname:"
        echo "    đặt tên miền, Service = HTTPS, URL = localhost:443, bật 'No TLS Verify' (nếu dùng --https) hoặc HTTP + localhost:80 (nếu không dùng --https)."
    else
        echo "Không cài được cloudflared. Cài thủ công theo hướng dẫn của Cloudflare rồi chạy: sudo cloudflared service install <TOKEN>" >&2
    fi
fi

if [[ $WITH_TAILSCALE -eq 1 ]]; then
    log "Truy cập từ xa qua Tailscale"
    command -v tailscale >/dev/null 2>&1 || curl -fsSL https://tailscale.com/install.sh | sh || true
    if command -v tailscale >/dev/null 2>&1; then
        systemctl enable --now tailscaled >/dev/null 2>&1 || true
        if [[ -n $TS_KEY ]]; then tailscale up --authkey "$TS_KEY" || true; else echo "  Mở đường link hiện ra bên dưới trên điện thoại/máy tính để đăng nhập Tailscale:"; tailscale up || true; fi
        echo "  ✓ Địa chỉ Tailscale của máy chủ: $(tailscale ip -4 2>/dev/null | head -n1) (cài Tailscale trên điện thoại/máy khác rồi mở https://<địa chỉ này>)"
    else
        echo "Không cài được Tailscale. Xem https://tailscale.com/download/linux" >&2
    fi
fi

log "Cho phép trang Cài đặt đổi IP máy chủ"
bash "$APP_DIR/scripts/install-network-helper.sh" || echo "Chưa cài được trợ giúp đổi IP (xem lỗi ở trên); chạy lại: sudo bash scripts/install-network-helper.sh" >&2
log "Cài helper tự cập nhật từ trang web"
WEB_USER="$WEB_USER" bash "$APP_DIR/scripts/install-web-updater.sh" || echo "Helper tự cập nhật web chưa sẵn sàng; hãy chạy lại scripts/install-web-updater.sh bằng root." >&2

log "Tự chạy khi bật máy"
SERVICES_TO_ENABLE=(cron nginx "$PHP_FPM_SERVICE" docker)
SERVICES_TO_ENABLE+=("${DB_SERVICES[@]}")
for svc in "${SERVICES_TO_ENABLE[@]}"; do
    if systemctl list-unit-files "${svc}.service" 2>/dev/null | grep -q "^${svc}.service"; then
        systemctl enable "$svc" >/dev/null 2>&1 && echo "  ✓ ${svc}: tự chạy khi bật máy"
    fi
done

log "Xong. Mở ${SCHEME}://${IP:-<ip-máy-chủ>}/setup để tạo database và tài khoản quản trị."
if [[ $WITH_HTTPS -eq 1 ]]; then
    echo "Điện thoại/máy khác cần cài chứng chỉ gốc để tin cậy HTTPS: mở http://${IP}/certs/rootCA.crt và cài đặt (xem docs/HUONG-DAN-CAI-DAT.html)."
else
    echo "Lưu ý: camera điện thoại cần HTTPS. Chạy lại script với --https để tạo chứng chỉ nội bộ."
fi
