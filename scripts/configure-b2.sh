#!/usr/bin/env bash
set -Eeuo pipefail

refuse() { printf '%s\n' "$1" >&2; exit 1; }

env_file=${1:-/var/www/uae-hrm/shared/backend.env}
[[ -f $env_file ]] || refuse "Env file not found: $env_file"
[[ ! -L $env_file ]] || refuse 'Pass the real shared backend.env file, not its symlink.'
[[ -w $env_file ]] || refuse "Env file is not writable: $env_file"

app_env=$(grep -E '^APP_ENV=' "$env_file" | tail -n 1 | cut -d= -f2- | tr -d '"' | tr -d "'" || true)
printf 'Target env file: %s\nTarget APP_ENV: %s\n' "$env_file" "${app_env:-unknown}"
[[ $app_env != production ]] || refuse 'Refusing to point a production environment at a staging bucket.'
[[ $app_env == staging ]] || printf 'Warning: this file is not marked APP_ENV=staging.\n'
printf '\nUse a bucket-scoped Backblaze B2 key with Read and Write access. Do not use the master key.\n\n'

IFS= read -r -p 'Bucket name: ' bucket
[[ $bucket =~ ^[a-z0-9][a-z0-9-]{4,61}[a-z0-9]$ ]] || refuse 'Bucket name must be 6-63 lowercase letters, numbers, or hyphens, and start and end with a letter or number.'

IFS= read -r -p 'S3 endpoint (for example https://s3.us-west-004.backblazeb2.com): ' endpoint
endpoint=${endpoint%/}
[[ $endpoint =~ ^https://s3\.([a-z0-9-]+)\.backblazeb2\.com$ ]] || refuse 'Endpoint must look like https://s3.us-west-004.backblazeb2.com.'
region=${BASH_REMATCH[1]}

IFS= read -r -p 'Application key ID (keyID): ' key_id
[[ -n $key_id && $key_id != *[[:space:]#]* ]] || refuse 'Key ID is missing or contains spaces or #.'

IFS= read -rs -p 'Application key (hidden): ' key_secret
printf '\n'
[[ -n $key_secret && $key_secret != *[[:space:]#]* ]] || refuse 'Application key is missing or contains spaces or #.'

backup="${env_file}.before-b2.$(date -u +%Y%m%dT%H%M%SZ)"
umask 077
cp -p -- "$env_file" "$backup"
tmp=$(mktemp "${env_file}.tmp.XXXXXX")
trap 'rm -f -- "$tmp"' EXIT

grep -vE '^(FILESYSTEM_DISK|AWS_ACCESS_KEY_ID|AWS_SECRET_ACCESS_KEY|AWS_DEFAULT_REGION|AWS_BUCKET|AWS_ENDPOINT|AWS_USE_PATH_STYLE_ENDPOINT|AWS_URL)=' "$env_file" > "$tmp" || true
if [[ -s $tmp ]] && [[ $(tail -c 1 "$tmp" | wc -l | tr -d ' ') -eq 0 ]]; then
  printf '\n' >> "$tmp"
fi
{
  printf '\n# Private object storage (Backblaze B2, S3-compatible API)\n'
  printf 'FILESYSTEM_DISK=s3\n'
  printf 'AWS_ACCESS_KEY_ID=%s\n' "$key_id"
  printf 'AWS_SECRET_ACCESS_KEY=%s\n' "$key_secret"
  printf 'AWS_DEFAULT_REGION=%s\n' "$region"
  printf 'AWS_BUCKET=%s\n' "$bucket"
  printf 'AWS_ENDPOINT=%s\n' "$endpoint"
  printf 'AWS_USE_PATH_STYLE_ENDPOINT=false\n'
} >> "$tmp"
cat -- "$tmp" > "$env_file"

printf '\nUpdated %s\nBackup saved at %s\n' "$env_file" "$backup"
printf '\nNext, from the active backend release:\n'
printf '  php artisan config:cache\n'
printf '  php artisan storage:preflight --probe\n'
printf '  sudo systemctl restart php8.5-fpm\n'
