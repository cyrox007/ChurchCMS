#!/usr/bin/env bash

set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"

temp="${RUNNER_TEMP:-/tmp}"
log="$temp/churchcms-rc-installer.log"
cookies="$temp/churchcms-rc-cookies.txt"
server_pid=''

cleanup() {
    code=$?
    if [[ "$code" -ne 0 && -f "$log" ]]; then
        echo '--- Лог installer ---' >&2
        cat "$log" >&2 || true
    fi
    if [[ -n "$server_pid" ]]; then
        kill "$server_pid" 2>/dev/null || true
    fi
    exit "$code"
}
trap cleanup EXIT

start_server() {
    # Apache уже запущен из изолированной HTTP-проверки; его жизненным циклом управляет вызывающий скрипт.
    if [[ "${CHURCHCMS_RC_EXTERNAL_SERVER:-0}" == 1 ]]; then return; fi
    php -S 127.0.0.1:18080 -t "$root" >"$log" 2>&1 &
    server_pid=$!
}

stop_server() {
    if [[ -n "$server_pid" ]]; then
        kill "$server_pid" 2>/dev/null || true
        wait "$server_pid" 2>/dev/null || true
        server_pid=''
    fi
}

csrf_from() {
    sed -n 's/.*name="csrf_token" value="\([^"]*\)".*/\1/p' "$1" | head -1
}

rm -f config/local.php
mkdir -p storage/cache storage/logs storage/sessions storage/rate-limits storage/uploads
start_server

step2="$temp/churchcms-rc-step2.html"
ready='0'
for attempt in $(seq 1 30); do
    if [[ -n "$server_pid" ]] && ! kill -0 "$server_pid" 2>/dev/null; then
        echo 'PHP-сервер installer завершился раньше времени.' >&2
        exit 1
    fi
    if curl --fail --silent --show-error \
        --cookie-jar "$cookies" \
        'http://127.0.0.1:18080/install.php?step=2' \
        -o "$step2"; then
        ready='1'
        break
    fi
    sleep 1
done

test "$ready" = '1'
csrf="$(csrf_from "$step2")"
test -n "$csrf"

step3="$temp/churchcms-rc-step3.html"
curl --fail --silent --show-error \
    --cookie "$cookies" \
    --cookie-jar "$cookies" \
    --data-urlencode "csrf_token=$csrf" \
    --data-urlencode 'step=2' \
    --data-urlencode 'site_name=ChurchCMS RC' \
    --data-urlencode 'profile=parish' \
    --data-urlencode 'site_url=http://127.0.0.1:18080' \
    --data-urlencode "db_driver=${CHURCHCMS_RC_DB_DRIVER:-pgsql}" \
    --data-urlencode 'db_host=127.0.0.1' \
    --data-urlencode "db_port=${CHURCHCMS_RC_DB_PORT:-5432}" \
    --data-urlencode 'db_name=churchcms' \
    --data-urlencode 'db_user=churchcms' \
    --data-urlencode "db_password=${CHURCHCMS_RC_DB_PASSWORD:-churchcms}" \
    'http://127.0.0.1:18080/install.php?step=2' \
    -o "$step3"

grep -q '3. Создадим администратора' "$step3"
csrf="$(csrf_from "$step3")"
test -n "$csrf"

finished="$temp/churchcms-rc-finished.html"
admin_password="${CHURCHCMS_RC_ADMIN_PASSWORD:-ChurchCMS-RC-Password-2026!}"
curl --fail --silent --show-error \
    --cookie "$cookies" \
    --cookie-jar "$cookies" \
    --data-urlencode "csrf_token=$csrf" \
    --data-urlencode 'step=3' \
    --data-urlencode 'admin_name=Администратор RC' \
    --data-urlencode 'admin_username=rc-admin' \
    --data-urlencode 'admin_email=rc@example.test' \
    --data-urlencode "admin_password=$admin_password" \
    --data-urlencode "admin_password_confirm=$admin_password" \
    'http://127.0.0.1:18080/install.php?step=3' \
    -o "$finished"

grep -q 'ChurchCMS установлена' "$finished"
php -r '$c=require "config/local.php"; exit(($c["installation"]["completed"] ?? false) === true ? 0 : 1);'

php -r '
require "core.php";
$manager = \ChurchCMS\Core\DatabaseManager::getInstance();
$expected = getenv("CHURCHCMS_RC_DB_DRIVER") ?: "pgsql";
if ($manager->backend()->value !== $expected) {
    throw new RuntimeException("Установщик сохранил неверный тип базы.");
}
$pdo = $manager->connection();
$user = $pdo->prepare("SELECT COUNT(*) FROM admin_users WHERE username=:username AND status=:status");
$user->execute(["username"=>"rc-admin","status"=>"active"]);
$roles = $pdo->prepare("SELECT COUNT(*) FROM admin_user_roles aur JOIN admin_users u ON u.id=aur.user_id JOIN roles r ON r.id=aur.role_id WHERE u.username=:username AND r.role_key=:role");
$roles->execute(["username"=>"rc-admin","role"=>"superadmin"]);
if ((int) $user->fetchColumn() !== 1 || (int) $roles->fetchColumn() !== 1) {
    throw new RuntimeException("Не создан первый администратор или не назначена роль.");
}
'

# Новый worker обязан прочитать уже завершённую установку с диска и закрыть installer.
# Перезапуск исключает ложный результат от OPcache одного и того же тестового процесса.
# При внешнем Apache тестовый профиль отключает OPcache, поэтому перезапуск не нужен.
stop_server
start_server
sleep 1
status="$(curl --silent --output "$temp/churchcms-rc-locked.txt" --write-out '%{http_code}' 'http://127.0.0.1:18080/install.php')"
test "$status" = '404'
grep -q 'Installer is locked' "$temp/churchcms-rc-locked.txt"

echo 'Web-installer RC проверен.'
