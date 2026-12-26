#!/usr/bin/env bash
# Makes a running test site record the PHP lines its requests run, for the E2E coverage report.
#
# Usage: test/e2e/coverage-report/setup.sh <wordpress container>
set -euo pipefail

container="${1:?Pass the name of the WordPress container, from docker ps.}"
root="$(cd "$(dirname "$0")/../../.." && pwd)"

# Only this run's lines count. The site's web server writes them as its own user.
rm -rf "$root/coverage/e2e"
mkdir -p "$root/coverage/e2e/php"
chmod 777 "$root/coverage/e2e" "$root/coverage/e2e/php"

docker exec -u root "$container" sh -c 'php -d extension=pcov -m 2>/dev/null | grep -qx pcov || pecl install pcov-1.0.12 > /dev/null'
docker exec -i -u root "$container" sh -c 'cat > /usr/local/etc/php/conf.d/zz-e2e-coverage.ini' < "$root/test/e2e/coverage-report/php.ini"
docker exec -u root "$container" apachectl -k graceful
