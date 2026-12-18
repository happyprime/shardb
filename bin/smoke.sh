#!/usr/bin/env bash
# Installs a WordPress multisite on SharDB in Docker and runs core code paths against it.
#
#   bin/smoke.sh [--php 8.3] [--db mysql:8.4] [--wp 7.2]
#
# The network has 16 partitions. tests/smoke/run.sh installs it with WP-CLI, then
# tests/smoke/smoke.php creates and deletes sites, writes options and posts, pages a
# WP_Query, and runs dbDelta(), checking each result on the server as root. Exits non-zero on
# any failed check or any PHP error raised in db.php or db-settings.php. Containers and
# volumes are removed on exit.
#
# SHARDB_TEST_DROPIN=/path/to/db.php runs it against that copy of the drop-in.
set -euo pipefail

php=8.3
db=mysql:8.4
wp=7.2
while [[ $# -gt 0 ]]; do
	case "$1" in
	--php) php=$2; shift 2 ;;
	--db) db=$2; shift 2 ;;
	--wp) wp=$2; shift 2 ;;
	-h | --help) sed -n '2,13p' "$0"; exit 0 ;;
	*) echo "Unknown argument: $1" >&2; exit 2 ;;
	esac
done

repo=$(cd "$(dirname "$0")/.." && pwd)
name="${SHARDB_DOCKER_PREFIX:-shardb-smoke}-$$"
port=3307
prefix=shardb_smoke_

cleanup() {
	docker rm -f "$name-db" >/dev/null 2>&1 || true
	docker volume rm "$name-sock" "$name-wp" >/dev/null 2>&1 || true
}
trap cleanup EXIT

dropin=()
if [[ -n "${SHARDB_TEST_DROPIN:-}" ]]; then
	dropin=(-v "$SHARDB_TEST_DROPIN":/dropin/db.php:ro -e SMOKE_DROPIN=/dropin/db.php)
fi

"$repo/bin/db-start.sh" "$name" "$db" "$port"

sql="CREATE USER IF NOT EXISTS 'shardb_app'@'%' IDENTIFIED BY 'shardb_app';
GRANT ALL ON \`shardb\\_smoke\\_%\`.* TO 'shardb_app'@'%';
CREATE DATABASE ${prefix}global;"
for i in 0 1 2 3 4 5 6 7 8 9 a b c d e f; do
	sql+=$'\n'"CREATE DATABASE ${prefix}$i;"
done
docker exec -i "$name-db" sh -c 'c=mysql; command -v mariadb >/dev/null && c=mariadb; $c -uroot -proot' <<<"$sql"

docker volume create "$name-wp" >/dev/null
docker run --rm -v "$name-wp":/var/www/html "wordpress:${wp}-php${php}-apache" \
	sh -c 'cp -a /usr/src/wordpress/. /var/www/html/'

docker run --rm --user 0 --network "container:$name-db" \
	-v "$name-wp":/var/www/html -v "$repo":/repo:ro \
	-e SMOKE_PORT="$port" -e SMOKE_PREFIX="$prefix" -e SMOKE_ROOT_PASSWORD=root \
	${dropin[@]+"${dropin[@]}"} \
	"wordpress:cli-php${php}" sh /repo/tests/smoke/run.sh
