#!/usr/bin/env bash
set -euo pipefail
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
application="${1:-}"
if [[ -n "$application" && "$application" != --application ]]; then
    echo "Использование: bash tools/apache-http-smoke.sh [--application]" >&2; exit 2
fi
if [[ "$application" == --application && "$(id -u)" == 0 ]]; then
    echo "Проверку приложения запускайте непривилегированным пользователем CI." >&2; exit 2
fi
tmp="$(mktemp -d)"
port="${CHURCHCMS_APACHE_TEST_PORT:-18794}"
modules="${APACHE_MODULE_DIR:-/usr/lib/apache2/modules}"
server_pid=''
stop_server() {
    if [[ -n "$server_pid" ]]; then
        kill "$server_pid" 2>/dev/null || true
        wait "$server_pid" 2>/dev/null || true
        server_pid=''
    fi
}
cleanup() {
    local code=$?
    stop_server
    if [[ "$code" != 0 ]]; then cat "$tmp/error.log" "$tmp/server.log" 2>/dev/null || true; fi
    rm -rf "$tmp"
    exit "$code"
}
trap cleanup EXIT
chmod 755 "$tmp"
web="$tmp/site"
mkdir -p "$web"/{config,storage/uploads,.git,docs,unknown,.well-known/acme-challenge,themes/default/assets/css}
cp "$root/.htaccess" "$web/.htaccess"
# Только синтетические данные, без настоящих секретов и без БД.
for file in .env .git/config config/local.php storage/uploads/private.txt docs/readme.md unknown/data.txt dump.sql index.php.bak core.php random.phtml .well-known/acme-challenge/bad.php themes/default/assets/css/site.css; do
    printf 'SYNTHETIC_PRIVATE_MARKER\n' > "$web/$file"
done
printf 'ПУБЛИЧНАЯ ТОЧКА ВХОДА\n' > "$web/index.php"
printf 'МАСТЕР УСТАНОВКИ\n' > "$web/install.php"
printf 'acme-ok\n' > "$web/.well-known/acme-challenge/probe"
ln -s "$web/.env" "$web/.well-known/acme-challenge/secret-link"
# Проверяется маршрутизация Apache, а не исполнение PHP: точки входа — текстовые заглушки.
user="$(id -un)"; group="$(id -gn)"
if [[ "$(id -u)" == 0 ]]; then user=www-data; group=www-data; fi
start_server() {
    local rewrite="$1" mode="$2"
    stop_server
    cat > "$tmp/httpd.conf" <<CONF
ServerRoot "$tmp"
Listen 127.0.0.1:$port
ServerName localhost
PidFile "$tmp/httpd.pid"
ErrorLog "$tmp/error.log"
LoadModule mpm_prefork_module "$modules/mod_mpm_prefork.so"
LoadModule authz_core_module "$modules/mod_authz_core.so"
LoadModule dir_module "$modules/mod_dir.so"
LoadModule mime_module "$modules/mod_mime.so"
TypesConfig /etc/mime.types
User $user
Group $group
<Directory />
    Require all denied
</Directory>
CONF
    if [[ "$rewrite" == yes ]]; then printf 'LoadModule rewrite_module "%s/mod_rewrite.so"\n' "$modules" >> "$tmp/httpd.conf"; fi
    if [[ "$mode" == include ]]; then
        sed "s|/var/www/churchcms|$web|g" "$root/deploy/apache/churchcms.conf.example" >> "$tmp/httpd.conf"
    else
        cat >> "$tmp/httpd.conf" <<CONF
DocumentRoot "$web"
<Directory "$web">
    Options FollowSymLinks
    AllowOverride All
    Require all granted
</Directory>
CONF
    fi
    if [[ -n "${php_module:-}" ]]; then
        cat >> "$tmp/httpd.conf" <<CONF
LoadModule php_module "$php_module"
<FilesMatch "\.php$">
    SetHandler application/x-httpd-php
</FilesMatch>
php_admin_flag opcache.enable Off
php_admin_value session.save_path "$tmp/sessions"
CONF
    fi
    apache2 -f "$tmp/httpd.conf" -t
    setsid apache2 -f "$tmp/httpd.conf" -DFOREGROUND > "$tmp/server.log" 2>&1 &
    server_pid=$!
    for _ in {1..50}; do
        if curl -s -o /dev/null "http://127.0.0.1:$port/"; then return; fi
        kill -0 "$server_pid"; sleep 0.1
    done
    echo 'Apache не запустился.' >&2; exit 1
}
request() {
    local path="$1" expected="$2" marker="${3:-}" code
    code="$(curl --path-as-is -sS -o "$tmp/body" -w '%{http_code}' "http://127.0.0.1:$port$path")"
    if [[ ! "$code" =~ ^($expected)$ ]] || grep -q SYNTHETIC_PRIVATE_MARKER "$tmp/body"; then
        printf 'Ошибка HTTP: %s, получено %s, ожидалось %s\n' "$path" "$code" "$expected" >&2; exit 1
    fi
    if [[ -n "$marker" ]]; then grep -Fq "$marker" "$tmp/body"; fi
}
for mode in override include; do
    start_server yes "$mode"
    for path in / /index.php /admin/login '/_theme-asset?theme=default&file=css%2Fsite.css' /media/example/file; do
        request "$path" 200 'ПУБЛИЧНАЯ ТОЧКА ВХОДА'
    done
    request /install.php 200 'МАСТЕР УСТАНОВКИ'
    request /.well-known/acme-challenge/probe 200 acme-ok
    for path in /.env /%2eenv /.git/config /config/local.php /storage/uploads/private.txt /docs/readme.md /unknown/data.txt /dump.sql /index.php.bak /core.php /random.phtml /core.php/extra /index.php/extra /install.php/extra /themes/default/assets/css/site.css /.well-known/acme-challenge/bad.php /.well-known/acme-challenge/secret-link /dump.sql/extra /unknown /unknown/; do
        request "$path" '403|404'
    done
    start_server no "$mode"
    for path in / /index.php /install.php /.env /config/local.php /dump.sql /core.php /.well-known/acme-challenge/probe; do
        request "$path" '403|404'
    done
    printf 'Apache: %s — правила с mod_rewrite и без него проверены.\n' "$mode"
done

if [[ "$application" == --application ]]; then
    stop_server
    # Реальное приложение проверяется только на отдельной копии и тестовой PostgreSQL.
    web="$tmp/application"
    mkdir -p "$web" "$tmp/sessions"
    cp -a "$root/." "$web/"
    port=18080
    php_module="${APACHE_PHP_MODULE:-$modules/libphp8.6.so}"
    test -f "$php_module"
    start_server yes include
    base="http://127.0.0.1:$port"
    curl -sS -D "$tmp/headers" -o /dev/null "$base/"
    grep -Eq '^HTTP/1\.[01] 302' "$tmp/headers"
    grep -Eiq '^Location: /install\.php' "$tmp/headers"
    # Переиспользуем уже существующую проверку реального установщика.
    CHURCHCMS_RC_EXTERNAL_SERVER=1 RUNNER_TEMP="$tmp" bash "$web/tools/release-candidate-installer.sh"
    request /health 200 '"status":"ok"'
    request /admin/login 200 'Вход в ChurchCMS'
    curl -fsS -c "$tmp/admin-cookies" "$base/admin/login" -o "$tmp/login"
    csrf="$(sed -n 's/.*name="csrf_token" value="\([^"]*\)".*/\1/p' "$tmp/login" | head -1)"
    test -n "$csrf"
    curl -fsS -b "$tmp/admin-cookies" -c "$tmp/admin-cookies" -o /dev/null \
        --data-urlencode "csrf_token=$csrf" --data-urlencode 'username=rc-admin' \
        --data-urlencode "password=${CHURCHCMS_RC_ADMIN_PASSWORD:-ChurchCMS-RC-Password-2026!}" "$base/admin/login"
    code="$(curl -sS -b "$tmp/admin-cookies" -o "$tmp/admin" -w '%{http_code}' "$base/admin")"
    test "$code" = 200
    grep -q 'admin-content' "$tmp/admin"
    curl -fsS -D "$tmp/css-headers" -o "$tmp/css" "$base/_theme-asset?theme=default&file=css%2Fsite.css"
    grep -Eiq '^Content-Type: text/css' "$tmp/css-headers"
    cmp "$web/themes/default/assets/css/site.css" "$tmp/css"
    (cd "$web"; CHURCHCMS_APACHE_SMOKE_URL="$base" php tools/media-public-blob-smoke.php)
    request /config/local.php '403|404'
    echo 'Реальная установка, вход, CSS и выдача медиа через Apache проверены.'
fi
