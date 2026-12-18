#!/usr/bin/env bash
# End-to-end update test against a running wp-env (npm run env:start).
# Builds the fixtures on the host, then runs tests/e2e/run.sh inside the cli container
# in one go (every wp-env call is slow, so we make only one).
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

echo "== Building fixtures"
python3 "$root/tests/e2e/build-fixtures.py"

npx --no-install wp-env run cli --env-cwd=/var/www/html bash wp-content/repoupdater-e2e/run.sh
