#!/usr/bin/env bash
# Run all project checks without an AI agent.
# Usage: scripts/run-all-tests.sh [--browser | --release]
#   (no flag)   preflight, backend SQLite + PostgreSQL, frontend, Python tests
#   --browser   the above plus one full Playwright browser run
#   --release   the above plus three full Playwright runs (release gate)
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
ROOT="$PWD"

MODE=fast
case ${1:-} in
  '') ;;
  --browser) MODE=browser ;;
  --release) MODE=release ;;
  *) printf 'Usage: %s [--browser | --release]\n' "$0" >&2; exit 2 ;;
esac

for tool in php composer node npm python3 docker; do
  command -v "$tool" >/dev/null || { echo "Install $tool and add it to PATH." >&2; exit 1; }
done
[[ -f backend/vendor/bin/phpunit ]] || { echo "Dependencies missing. Run: (cd backend && composer install)" >&2; exit 1; }
[[ -d frontend/node_modules ]] || { echo "Dependencies missing. Run: (cd frontend && npm ci)" >&2; exit 1; }
if [[ $MODE != fast ]]; then
  [[ -f qa/node_modules/.bin/playwright ]] || { echo "Dependencies missing. Run: (cd qa && npm ci)" >&2; exit 1; }
fi

# Public, test-only key from the release QA workflow. Not a real secret.
TEST_KEY='base64:dGVzdC1rZXktZm9yLWhybS1xYS1vbmx5LWFhYWFhYWE='
EVIDENCE_DIR=$(mktemp -d "${TMPDIR:-/tmp}/hrm-tests.XXXXXX")
FAILED_STEPS=""
SKIPPED_STEPS=""

echo "Evidence directory: $EVIDENCE_DIR"

if ! docker info >/dev/null 2>&1; then
  echo "Docker is not running. Start Docker Desktop and run again." >&2
  exit 1
fi
DB_WAS_RUNNING=$(docker compose -f docker-compose.testing.yml -p hrm-qa ps --status running -q postgres)
docker compose -f docker-compose.testing.yml -p hrm-qa up -d --wait postgres
cleanup() {
  if [[ -z "$DB_WAS_RUNNING" ]]; then
    docker compose -f docker-compose.testing.yml -p hrm-qa stop postgres >/dev/null 2>&1 || true
  fi
}
trap cleanup EXIT

step() {
  local name="$1"
  echo
  echo "=== $name ==="
  if "$name"; then
    echo "PASS: $name"
  else
    echo "FAIL: $name"
    FAILED_STEPS="${FAILED_STEPS}  - $name"$'\n'
  fi
}

step_preflight() {
  bash scripts/check-project.sh --postgres
}

step_backend_sqlite() {
  (cd backend && APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=':memory:' DATABASE_URL='' APP_KEY="$TEST_KEY" \
    HRM_QA_EVIDENCE_DIR="$EVIDENCE_DIR/concurrency" \
    php -d memory_limit=512M vendor/bin/phpunit --log-junit "$EVIDENCE_DIR/backend-sqlite.xml")
}

step_backend_postgres() {
  (cd backend && APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=':memory:' DATABASE_URL='' APP_KEY="$TEST_KEY" \
    HRM_QA_EVIDENCE_DIR="$EVIDENCE_DIR/concurrency" \
    php -d memory_limit=512M vendor/bin/phpunit -c phpunit.postgres.xml --log-junit "$EVIDENCE_DIR/backend-postgres.xml")
}

step_frontend() {
  local result=0
  (cd frontend && npx nuxt prepare) || return 1
  (cd frontend && npm run test) || result=1
  (cd frontend && npm run lint) || result=1
  (cd frontend && npm run typecheck) || result=1
  return "$result"
}

step_python() {
  local result=0 py
  python3 -m unittest discover -s qa -p 'test_*.py' || result=1
  py=python3
  if [[ -x "$ROOT/automation/.venv/bin/python" ]]; then
    py="$ROOT/automation/.venv/bin/python"
  fi
  if "$py" -c 'import pytest, openpyxl' >/dev/null 2>&1; then
    (cd automation && "$py" -m pytest tests/unit -q) || result=1
  else
    echo "SKIP: automation unit tests. Install pytest and openpyxl: python3 -m pip install -r automation/requirements.txt"
    SKIPPED_STEPS="${SKIPPED_STEPS}  - automation unit tests"$'\n'
  fi
  return "$result"
}

run_browser() {
  local runs="$1" attempt=1 result=0
  while (( attempt <= runs )); do
    echo
    echo "--- Playwright run $attempt of $runs ---"
    (cd qa && npm run qa -- --evidence-dir "$EVIDENCE_DIR/browser-$attempt") || result=1
    attempt=$((attempt + 1))
  done
  if [[ -d "$EVIDENCE_DIR/browser-1" ]]; then
    python3 qa/timing-summary.py "$EVIDENCE_DIR/browser-1" || true
  fi
  return "$result"
}

step_browser() {
  run_browser 1
}

step_release_browser() {
  run_browser 3
}

step step_preflight
step step_backend_sqlite
step step_backend_postgres
step step_frontend
step step_python
if [[ $MODE == browser ]]; then
  step step_browser
elif [[ $MODE == release ]]; then
  step step_release_browser
fi

echo
echo "=== Summary ==="
if [[ -n "$SKIPPED_STEPS" ]]; then
  echo "Skipped:"
  printf '%s' "$SKIPPED_STEPS"
fi
if [[ -n "$FAILED_STEPS" ]]; then
  echo "Failed:"
  printf '%s' "$FAILED_STEPS"
  echo "Evidence: $EVIDENCE_DIR"
  exit 1
fi
echo "All selected checks passed."
echo "Evidence: $EVIDENCE_DIR"
