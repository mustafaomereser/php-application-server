#!/bin/bash
# Installs the server as a systemd service behind nginx, with a certificate from Let's Encrypt.
# Safe to run again: it keeps an existing certificate and rewrites the service and nginx files.
set -eu

ask() { # ask "question" "default"
    local answer
    read -r -p "$1${2:+ (default: $2)}: " answer
    echo "${answer:-$2}"
}

# Prints the nginx site. Without a certificate only the port 80 part: nginx does not start
# with certificate files that do not exist, and certbot needs a running nginx to create them.
nginx_config() { # nginx_config APP_NAME "DOMAINS" SOCKET ACME_DIR [CERT_DIR]
    local app=$1 domains=$2 socket=$3 acme=$4 cert=${5:-}

    cat <<EOL
upstream ${app}_backend {
    # No keepalive here: a worker serves one connection at a time, and a new
    # connection always goes to a free one. On a unix socket it costs next to nothing.
    server unix:$socket;
}

server {
    listen 80;
    server_name $domains;

    location /.well-known/acme-challenge/ {
        root $acme;
    }

    location / {
        return 301 https://\$host\$request_uri;
    }
}
EOL
    [ -n "$cert" ] || return 0
    cat <<EOL

server {
    listen 443 ssl;
    server_name $domains;

    ssl_certificate $cert/fullchain.pem;
    ssl_certificate_key $cert/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_session_cache shared:${app}_ssl:10m;
    ssl_session_timeout 1d;

    # Same as --max-upload of the server.
    client_max_body_size 16m;

    location / {
        proxy_pass http://${app}_backend;
        proxy_http_version 1.1;
        proxy_set_header Connection close;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        # proxy_buffering and proxy_request_buffering stay on: nginx waits for slow clients, not a worker.
    }
}
EOL
}

service_unit() { # service_unit APP_NAME APP_DIR PHP_BIN WORKERS MAX_REQUESTS MAX_WORKERS
    cat <<EOL
[Unit]
Description=PHP application server ($1)
After=network.target

[Service]
# validate_timestamps=0: files are not checked again, "systemctl reload $1" brings in new code.
# jit: remove it if a page behaves differently than under PHP-FPM.
# How many connections may wait for a worker: the kernel's 4096 are gone when thousands of visitors come at once. The + is for root.
ExecStartPre=-+/bin/sh -c 'read n < /proc/sys/net/core/somaxconn; [ "\$\$n" -ge 16384 ] || echo 16384 > /proc/sys/net/core/somaxconn'
ExecStart=$3 -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.validate_timestamps=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M $2/server.php --listen=unix:/run/$1/app.sock --app=$2/App.php --workers=$4 --max-workers=$6 --max-requests=$5 --request-timeout=300
ExecReload=/bin/kill -HUP \$MAINPID
WorkingDirectory=$2
RuntimeDirectory=$1
User=www-data
Group=www-data
Restart=always
# The signal goes to the main process only, it stops the workers after their running request.
KillMode=mixed
# A worker that takes all the memory is replaced, the others go on.
OOMPolicy=continue
LimitNOFILE=65536
TimeoutStopSec=40

[Install]
WantedBy=multi-user.target
EOL
}

# nginx refuses visitors above worker_connections, 768 in the packages; each needs two. Only raised, and put back if nginx does not like it.
nginx_room() {
    local conf=/etc/nginx/nginx.conf now
    now=$(sed -nE 's/^[[:space:]]*worker_connections[[:space:]]+([0-9]+);.*/\1/p' "$conf" | head -n 1)
    [ -n "$now" ] && [ "$now" -lt 32768 ] || return 0
    sudo cp -p "$conf" "$conf.before-$APP_NAME"
    sudo sed -i -E 's/^([[:space:]]*worker_connections[[:space:]]+)[0-9]+;/\132768;/' "$conf"
    grep -qE '^[[:space:]]*worker_rlimit_nofile' "$conf" || sudo sed -i '1i worker_rlimit_nofile 65536;' "$conf"
    if ! sudo nginx -t 2> /dev/null; then
        sudo mv "$conf.before-$APP_NAME" "$conf"
        echo "worker_connections in $conf could not be raised, going on."
    fi
}

install_site() { # install_site [CERT_DIR]
    nginx_config "$APP_NAME" "$DOMAINS" "/run/$APP_NAME/app.sock" "$ACME_DIR" "${1:-}" | sudo tee "/etc/nginx/sites-available/$APP_NAME" > /dev/null
    sudo ln -sf "/etc/nginx/sites-available/$APP_NAME" /etc/nginx/sites-enabled/
    nginx_room
    sudo nginx -t
    sudo systemctl reload-or-restart nginx
}

APP_NAME=$(ask "App name" myphpapp)
WORKERS=$(ask "Number of workers" 4)
MAX_WORKERS=$(ask "Most workers, while all of them wait for a database or another service" $((WORKERS * 8)))
MAX_REQUESTS=$(ask "Max requests per worker" 1000)
DOMAIN=$(ask "Domain (e.g. example.com)" "")
[ -n "$DOMAIN" ] || { echo "A domain is required."; exit 1; }
WWW=$(ask "Serve www.$DOMAIN as well? Its DNS record must exist (y/n)" y)
EMAIL=$(ask "E-mail for Let's Encrypt (empty: none)" "")

DOMAINS=$DOMAIN
[ "$WWW" = y ] && DOMAINS="$DOMAIN www.$DOMAIN"
APP_DIR="/var/www/$APP_NAME"
ACME_DIR="/var/www/$APP_NAME-acme"
CERT_DIR="/etc/letsencrypt/live/$DOMAIN"

echo "== Packages"
PACKAGES=()
command -v php > /dev/null || PACKAGES+=(php-cli)
command -v nginx > /dev/null || PACKAGES+=(nginx)
command -v certbot > /dev/null || PACKAGES+=(certbot)
if [ ${#PACKAGES[@]} -gt 0 ]; then
    sudo apt-get update
    # The packages ask nothing (time zone, services to restart).
    sudo DEBIAN_FRONTEND=noninteractive apt-get install -y "${PACKAGES[@]}"
fi
PHP_BIN=$(command -v php)
php -r 'exit(PHP_VERSION_ID < 80200 ? 1 : 0);' || { echo "PHP 8.2 or higher is needed, this is $(php -r 'echo PHP_VERSION;')."; exit 1; }
# A package of its own up to PHP 8.4, part of PHP after that.
if ! php -m | grep -q 'Zend OPcache'; then
    sudo DEBIAN_FRONTEND=noninteractive apt-get install -y "php$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')-opcache"
fi
for extension in pcntl posix sockets; do
    php -m | grep -qx "$extension" || { echo "PHP needs the extension $extension."; exit 1; }
done

echo "== Application in $APP_DIR"
sudo mkdir -p "$APP_DIR" "$ACME_DIR"
if [ "$(pwd -P)" != "$(cd "$APP_DIR" && pwd -P)" ]; then
    tar --exclude=./.git --exclude='*.pem' -cf - . | sudo tar --no-same-owner -xf - -C "$APP_DIR"
fi
sudo chown -R www-data:www-data "$APP_DIR"

echo "== Service"
if command -v systemctl > /dev/null; then
    service_unit "$APP_NAME" "$APP_DIR" "$PHP_BIN" "$WORKERS" "$MAX_REQUESTS" "$MAX_WORKERS" | sudo tee "/etc/systemd/system/$APP_NAME.service" > /dev/null
    sudo systemctl daemon-reload
    sudo systemctl enable "$APP_NAME"
    sudo systemctl restart "$APP_NAME"
    # Ready when it says so in its log; an application with an error never does.
    START=$(systemctl show -P InvocationID "$APP_NAME")
    for try in {1..15}; do
        sudo journalctl "_SYSTEMD_INVOCATION_ID=$START" -o cat --no-pager | grep -q 'Workers ready' && break
        if [ "$try" = 15 ]; then
            sudo journalctl -u "$APP_NAME" -n 15 --no-pager
            echo "The server does not start, see the log above."
            exit 1
        fi
        sleep 1
    done
else
    echo "systemd not found. Start the server yourself, listening on unix:/run/$APP_NAME/app.sock"
fi

echo "== nginx and certificate"
if ! sudo test -f "$CERT_DIR/fullchain.pem"; then
    install_site
    CERTBOT=(--agree-tos --register-unsafely-without-email)
    [ -n "$EMAIL" ] && CERTBOT=(--agree-tos -m "$EMAIL")
    for name in $DOMAINS; do CERTBOT+=(-d "$name"); done
    # --cert-name fixes the directory; the hook also runs on every later renewal.
    sudo certbot certonly --webroot -w "$ACME_DIR" --cert-name "$DOMAIN" --non-interactive "${CERTBOT[@]}" --deploy-hook "systemctl reload nginx"
fi
install_site "$CERT_DIR"

echo
echo "Running at https://$DOMAIN"
echo "  deploy new code:  copy it to $APP_DIR, then  sudo systemctl reload $APP_NAME"
echo "  logs:             sudo journalctl -u $APP_NAME -f"
