#!/usr/bin/env bash
set -Eeuo pipefail

sha=${1:?Pass the verified git SHA}
artifact=${2:?Pass the output tar archive path}
[[ $sha =~ ^[0-9a-f]{40}$ ]] || { echo 'Expected a full git SHA.' >&2; exit 1; }
[[ $(git rev-parse HEAD) == "$sha" ]] || { echo 'Build checkout does not match the verified SHA.' >&2; exit 1; }
[[ -f frontend/.output/server/index.mjs ]] || { echo 'Verified Nuxt build artifact is missing.' >&2; exit 1; }
staging=$(mktemp -d)
trap 'rm -rf -- "$staging"' EXIT

# Export only deployable tracked paths from the verified revision.
git archive "$sha" backend/app backend/artisan backend/bootstrap backend/composer.json \
  backend/composer.lock backend/config backend/database backend/public backend/resources backend/routes \
  scripts/deploy-production.sh | tar -xf - -C "$staging"
mkdir -p "$staging/frontend"
cp -R frontend/.output "$staging/frontend/.output"
printf '%s\n' "$sha" > "$staging/RELEASE_SHA"
mkdir -p "$(dirname "$artifact")"
tar -czf "$artifact" -C "$staging" .
(cd "$(dirname "$artifact")" && sha256sum "$(basename "$artifact")" > "$(basename "$artifact").sha256")
