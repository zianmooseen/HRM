#!/usr/bin/env bash
set -Eeuo pipefail

root=${1:?Pass the deployment root}
release=${2:?Pass the staged release directory}
target=${3:?Pass the deployment environment}
frontend_service=${4:?Pass the Nuxt service}
fpm_service=${5:?Pass the PHP-FPM service}
nginx_service=${6:?Pass the Nginx service}
frontend_url=${7:?Pass the HTTPS frontend origin}
api_url=${8:?Pass the HTTPS Laravel origin}

log() { printf '\n[%s] %s\n' "$(date -u '+%FT%TZ')" "$*"; }
refuse() { printf '%s\n' "$1" >&2; exit 1; }

[[ $target == production || $target == staging ]] || refuse 'Invalid deployment environment.'
root=$(realpath -e -- "$root")
release=$(realpath -e -- "$release")
sha=$(cat "$release/RELEASE_SHA")
[[ $sha =~ ^[0-9a-f]{40}$ && $(dirname "$release") == "$root/releases" ]] || refuse 'Release is outside its configured release directory.'
release_name=$(basename "$release")
[[ $release_name =~ ^$sha-[0-9]+-[0-9]+$ ]] || refuse 'Release directory does not match its manifest.'
[[ -f "$release/frontend/.output/server/index.mjs" && -f "$release/backend/composer.lock" ]] || refuse 'The verified release artifact is incomplete.'
shared="$root/shared"
[[ -f "$shared/backend.env" && -d "$shared/backend-storage" && -f "$shared/deployment-target" ]] || refuse 'Provision shared settings and storage first.'
[[ $(cat "$shared/deployment-target") == "$target" ]] || refuse 'Shared target marker does not match the requested deployment environment.'
[[ ! -e "$root/current" || -L "$root/current" ]] || refuse 'Move the legacy live checkout to the documented release layout first.'
[[ ! -e "$release/backend/.env" && ! -e "$release/backend/storage" ]] || refuse 'Release artifact contains mutable application state.'

exec 9> "$root/.deployment.lock"
flock --nonblock 9 || refuse 'Another deployment or recovery operation holds the lock.'
previous=$(readlink "$root/current" || true)
maintenance=0
secret_file=''
next_link=''
finish() {
  local result=$?
  [[ -z $secret_file ]] || rm -f -- "$secret_file" "$secret_file.cookies"
  [[ -z $next_link ]] || rm -f -- "$next_link"
  if (( result != 0 && maintenance == 1 )); then
    printf 'Deployment failed in maintenance. Inspect this release and recorded database state before resuming. Previous release: %s\n' "${previous:-none}" >&2
  fi
}
trap finish EXIT

run_systemctl() {
  local action=$1 service=$2
  if command -v sudo >/dev/null 2>&1 && sudo -n systemctl "$action" "$service"; then
    return
  fi
  systemctl --no-ask-password "$action" "$service"
}

umask 027
mkdir -p "$release/backend/bootstrap/cache"
cd "$release/backend"
# Inherit the release group for Composer packages and generated Laravel caches.
if ! find . -type d -exec chmod g+s {} + || [[ ! -g . || ! -g bootstrap/cache ]]; then
  refuse 'The deploy account must belong to the backend release group.'
fi
ln -s "$shared/backend.env" "$release/backend/.env"
ln -s "$shared/backend-storage" "$release/backend/storage"
mkdir -p "$shared/backend-storage/"{app,framework/cache/data,framework/sessions,framework/views,logs}

log 'Install locked dependencies in the inactive release'
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
# Some distribution archives install owner-only files or reset group inheritance.
chgrp -R --reference=. vendor
chmod -R g+rX,o-rwx vendor
php artisan config:deployment-preflight --expected-environment="$target"
php artisan cache:preflight
php artisan schema:preflight
if [[ $target == production ]]; then
  php artisan storage:preflight
fi
[[ ! -f storage/framework/down ]] || refuse 'Application is already in maintenance. Resolve the active incident before deploying.'

log 'Enter shared maintenance and migrate the central and client schemas'
# The operator drains external workers and schedules before approving promotion.
maintenance_secret=$(php -r 'echo bin2hex(random_bytes(32));')
secret_file=$(mktemp)
chmod 600 "$secret_file"
# A maintenance bypass secret is written to the shared runtime file by Laravel.
# Suppress the Artisan command's normal message because it includes the bypass URL.
maintenance=1
php artisan down --secret="$maintenance_secret" > /dev/null
php artisan migrate --force
php artisan clients:upgrade --force
php artisan clients:sync-logins

log 'Cache release-local configuration and routes, and compile shared views'
php artisan config:cache
php artisan config:deployment-preflight --expected-environment="$target"
php artisan route:cache
php artisan view:cache

log 'Atomically switch the current release and restart services'
next_link="$root/.current-${release_name}"
ln -s "$release" "$next_link"
mv -Tf -- "$next_link" "$root/current"
next_link=''
run_systemctl restart "$frontend_service"
run_systemctl restart "$fpm_service"
run_systemctl reload "$nginx_service"
for service in "$frontend_service" "$fpm_service" "$nginx_service"; do
  systemctl is-active --quiet "$service"
done

log 'Verify Nuxt and Laravel through Nginx before exposing the release'
frontend_ok=0
for _ in {1..15}; do
  if [[ $(curl --silent --fail --max-time 5 --output /dev/null --write-out '%{http_code}' "$frontend_url/login") == 200 ]]; then
    frontend_ok=1
    break
  fi
  sleep 1
done
(( frontend_ok )) || refuse 'Nuxt login readiness check failed.'
# Use a curl config file to keep the bypass URL out of curl process arguments.
printf 'url = "%s/%s"\n' "$api_url" "$maintenance_secret" > "$secret_file"
cookie_file="$secret_file.cookies"
if ! status=$(curl --config "$secret_file" --silent --fail --max-time 10 --cookie-jar "$cookie_file" --output /dev/null --write-out '%{http_code}'); then
  rm -f -- "$cookie_file"
  refuse 'Laravel maintenance bypass readiness check failed.'
fi
if [[ $status != 302 ]] || [[ $(curl --silent --fail --max-time 10 --cookie "$cookie_file" --output /dev/null --write-out '%{http_code}' "$api_url/sanctum/csrf-cookie") != 204 ]]; then
  rm -f -- "$cookie_file"
  refuse 'Laravel CSRF readiness check failed.'
fi
rm -f -- "$cookie_file"
php artisan up
maintenance=0
log "Activated release $sha in $target"
