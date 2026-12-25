#!/usr/bin/env bash
set -Eeuo pipefail

artifact_dir=${1:?Pass the directory containing the verified release artifact}
sha=${2:?Pass the verified git SHA}
run=${3:?Pass the verification run ID}
attempt=${4:?Pass the verification run attempt}
for name in DROPLET_HOST DROPLET_USER DROPLET_PORT DROPLET_SSH_KEY DROPLET_KNOWN_HOSTS DEPLOY_PATH \
  DEPLOY_TARGET DEPLOY_FRONTEND_SERVICE DEPLOY_PHP_FPM_SERVICE DEPLOY_NGINX_SERVICE DEPLOY_FRONTEND_URL DEPLOY_API_URL; do
  [[ -n ${!name:-} ]] || { printf 'Missing deployment setting: %s\n' "$name" >&2; exit 1; }
done
[[ $sha =~ ^[0-9a-f]{40}$ && $run =~ ^[0-9]+$ && $attempt =~ ^[0-9]+$ ]] || exit 1
[[ $DEPLOY_TARGET == staging || $DEPLOY_TARGET == production ]] || exit 1
[[ $DROPLET_HOST =~ ^[a-zA-Z0-9][a-zA-Z0-9.-]*$ && $DROPLET_USER =~ ^[a-zA-Z_][a-zA-Z0-9_-]*$ && $DROPLET_PORT =~ ^[1-9][0-9]{0,4}$ ]] || exit 1
[[ $DEPLOY_PATH =~ ^(/[a-zA-Z0-9_-][a-zA-Z0-9_.-]*)+$ ]] || exit 1
for service in "$DEPLOY_FRONTEND_SERVICE" "$DEPLOY_PHP_FPM_SERVICE" "$DEPLOY_NGINX_SERVICE"; do
  [[ $service =~ ^[a-zA-Z0-9][a-zA-Z0-9_.@-]*$ ]] || exit 1
done
for url in "$DEPLOY_FRONTEND_URL" "$DEPLOY_API_URL"; do
  [[ $url =~ ^https://[a-zA-Z0-9][a-zA-Z0-9.-]*(:[0-9]{1,5})?$ ]] || { echo 'Use HTTPS origins for deployment health URLs.' >&2; exit 1; }
done

(cd "$artifact_dir" && sha256sum -c hrm-release.tar.gz.sha256)
digest=$(sha256sum "$artifact_dir/hrm-release.tar.gz" | cut -d ' ' -f 1)
[[ $digest =~ ^[0-9a-f]{64}$ ]] || exit 1
identity_dir=$(mktemp -d)
trap 'rm -rf -- "$identity_dir"' EXIT
umask 077
printf '%s\n' "$DROPLET_SSH_KEY" > "$identity_dir/key"
printf '%s\n' "$DROPLET_KNOWN_HOSTS" > "$identity_dir/known_hosts"
ssh_opts=(-o BatchMode=yes -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o GlobalKnownHostsFile=/dev/null \
  -o "UserKnownHostsFile=$identity_dir/known_hosts" -o "Port=$DROPLET_PORT" -i "$identity_dir/key")
host="$DROPLET_USER@$DROPLET_HOST"
release="$DEPLOY_PATH/releases/$sha-$run-$attempt"
ssh "${ssh_opts[@]}" "$host" "umask 027 && mkdir -- '$release'"
scp "${ssh_opts[@]}" "$artifact_dir/hrm-release.tar.gz" "$host:$release/.artifact.tar.gz"
ssh "${ssh_opts[@]}" "$host" bash -s -- "$DEPLOY_PATH" "$release" "$sha" "$digest" \
  "$DEPLOY_TARGET" "$DEPLOY_FRONTEND_SERVICE" "$DEPLOY_PHP_FPM_SERVICE" "$DEPLOY_NGINX_SERVICE" \
  "$DEPLOY_FRONTEND_URL" "$DEPLOY_API_URL" <<'REMOTE'
set -Eeuo pipefail
root=$1
release=$2
sha=$3
expected_digest=$4
shift 4
cd "$release"
printf '%s  .artifact.tar.gz\n' "$expected_digest" | sha256sum -c -
tar --no-same-owner -xzf .artifact.tar.gz
rm -- .artifact.tar.gz
[[ $(cat RELEASE_SHA) == "$sha" ]] || { echo 'Release manifest SHA mismatch.' >&2; exit 1; }
# The deploy account controls release contents. The service accounts need read/traverse access.
chmod -R g+rX,o-rwx "$release"
bash scripts/deploy-production.sh "$root" "$release" "$@"
REMOTE
