#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

case ${1:-} in
  ''|--postgres) ;;
  *) printf 'Usage: %s [--postgres]\n' "$0" >&2; exit 2 ;;
esac

for tool in php composer node npm git; do
  command -v "$tool" >/dev/null || { echo "Install $tool and add it to PATH." >&2; exit 1; }
done

required_paths=(
  "AGENTS.md"
  "README.md"
  "docker-compose.yml"
  "docker-compose.testing.yml"
  "docs/product-requirements.md"
  "docs/database-schema.md"
  "docs/api-contracts.md"
  "frontend/package.json"
  "backend/composer.json"
  "backend/phpunit.xml"
  "backend/phpunit.postgres.xml"
  "backend/config/seeding.php"
  "shared/types/api.ts"
  ".github/workflows/deploy-digitalocean.yml"
  ".github/workflows/release-qa.yml"
  ".github/workflows/reset-disposable-staging.yml"
  "scripts/deploy-production.sh"
  "scripts/package-release.sh"
  "scripts/transfer-release.sh"
)

for path in "${required_paths[@]}"; do
  if [[ ! -e "$path" ]]; then
    echo "Missing required path: $path" >&2
    exit 1
  fi
done

echo "Checking PHP version and required extensions..."
php -r '
  if (PHP_VERSION_ID < 80500) {
    fwrite(STDERR, "PHP 8.5+ is required; found " . PHP_VERSION . "\n");
    exit(1);
  }
  $required = ["ctype", "dom", "fileinfo", "mbstring", "openssl", "pdo_pgsql", "pdo_sqlite", "session", "xml"];
  foreach ($required as $ext) {
    if (!extension_loaded($ext)) {
      fwrite(STDERR, "Missing PHP extension: " . $ext . "\n");
      exit(1);
    }
  }
'

echo "Checking Composer manifest..."
(cd backend && composer validate --no-check-publish --strict)

echo "Checking Node.js version..."
node -e '
  const [major, minor] = process.versions.node.split(".").map(Number);
  if (major < 22 || (major === 22 && minor < 12)) {
    console.error("Node.js 22.12+ is required; found " + process.versions.node);
    process.exit(1);
  }
'

echo "Checking migration separation..."
if ls backend/database/migrations/*.php >/dev/null 2>&1; then
  echo "Unexpected root-level migrations found in backend/database/migrations/. Place them in platform/ or client/." >&2
  exit 1
fi
if ls backend/database/migrations/platform/*.php >/dev/null 2>&1; then
  :
else
  echo "No central platform migrations found in backend/database/migrations/platform/." >&2
  exit 1
fi
if ls backend/database/migrations/client/*.php >/dev/null 2>&1; then
  :
else
  echo "No client migrations found in backend/database/migrations/client/." >&2
  exit 1
fi

echo "Checking for disallowed env() calls outside backend/config..."
if grep -rn --include="*.php" '\benv(' backend/app backend/routes backend/database/seeders; then
  echo "Found direct env() calls outside backend/config. Move them to config files." >&2
  exit 1
fi

echo "Checking frontend dependencies..."
if [[ ! -d frontend/node_modules ]]; then
  echo "Warning: frontend/node_modules is missing. Run 'cd frontend && npm ci'." >&2
fi

echo "Checking shell script syntax..."
for script in scripts/*.sh; do
  bash -n "$script"
done

if command -v actionlint >/dev/null; then
  actionlint
elif command -v ruby >/dev/null; then
  ruby -ryaml -e 'ARGV.each { |file| YAML.safe_load(File.read(file), aliases: true, filename: file) }' .github/workflows/*.yml
else
  echo 'Workflow YAML validation skipped. Install actionlint or Ruby.' >&2
fi

if [[ ${1:-} == --postgres ]]; then
  php qa/runtime-check.php
fi

echo "Project verification checks passed."
