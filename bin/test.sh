#!/usr/bin/env bash
# Runs the test suite for one PHP, database, and WordPress combination in Docker.
#
#   bin/test.sh [--php 8.3] [--db mysql:8.4] [--wp 7.2] [phpunit arguments]
#
# The database listens on port 3307, so a host without a port would miss it, and puts its
# socket on a volume. PHP runs in the official wordpress:<wp>-php<php>-apache image, which
# holds that WordPress in /usr/src/wordpress, and shares the database container's network.
# Containers and the volume are removed on exit. Composer dependencies are installed in a
# composer:2 container when vendor/ is missing.
#
# SHARDB_TEST_DROPIN=/path/to/db.php runs the suite against that copy of the drop-in.
set -euo pipefail

php=8.3
db=mysql:8.4
wp=7.2
while [[ $# -gt 0 ]]; do
	case "$1" in
	--php) php=$2; shift 2 ;;
	--db) db=$2; shift 2 ;;
	--wp) wp=$2; shift 2 ;;
	-h | --help) sed -n '2,12p' "$0"; exit 0 ;;
	--) shift; break ;;
	*) break ;;
	esac
done

repo=$(cd "$(dirname "$0")/.." && pwd)
name="${SHARDB_DOCKER_PREFIX:-shardb-test}-$$"
port=3307
sock=/var/run/mysqld

cleanup() {
	docker rm -f "$name-db" >/dev/null 2>&1 || true
	docker volume rm "$name-sock" >/dev/null 2>&1 || true
}
trap cleanup EXIT

if [[ ! -f "$repo/vendor/autoload.php" ]]; then
	docker run --rm -e COMPOSER_HOME=/tmp/composer -v "$repo":/app -w /app composer:2 \
		composer install --no-interaction --no-progress
fi

dropin=()
if [[ -n "${SHARDB_TEST_DROPIN:-}" ]]; then
	dropin=(-v "$SHARDB_TEST_DROPIN":/dropin/db.php:ro -e SHARDB_TEST_DROPIN=/dropin/db.php)
fi

"$repo/bin/db-start.sh" "$name" "$db" "$port"

docker run --rm --name "$name-php" --network "container:$name-db" \
	-v "$name-sock":"$sock" -v "$repo":/repo:ro -w /repo \
	-e SHARDB_TEST_DB_HOST="127.0.0.1:$port" \
	-e SHARDB_TEST_ROOT_PASSWORD=root \
	-e SHARDB_TEST_SOCKET="$sock/mysqld.sock" \
	-e WP_CORE_DIR=/usr/src/wordpress \
	${dropin[@]+"${dropin[@]}"} \
	"wordpress:${wp}-php${php}-apache" \
	php vendor/bin/phpunit "$@"
