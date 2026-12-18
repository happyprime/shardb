#!/usr/bin/env bash
# Starts a throwaway MySQL or MariaDB container and waits until it accepts TCP connections.
#
#   bin/db-start.sh <name> <image> [port]
#
# Creates container <name>-db and volume <name>-sock (the socket directory). Root's password is
# "root". The data directory is a tmpfs. The caller removes both.
set -euo pipefail

name=$1
image=$2
port=${3:-3307}

docker volume create "$name-sock" >/dev/null
docker run -d --name "$name-db" \
	-e MYSQL_ROOT_PASSWORD=root -e MARIADB_ROOT_PASSWORD=root \
	-v "$name-sock":/var/run/mysqld --tmpfs /var/lib/mysql \
	"$image" --port="$port" --socket=/var/run/mysqld/mysqld.sock >/dev/null

# The image's first-run setup uses a server without networking, so a TCP answer means the real one.
ping="a=mysqladmin; command -v mariadb-admin >/dev/null && a=mariadb-admin; \$a ping -h127.0.0.1 -P$port -uroot -proot --silent"
for _ in $(seq 1 120); do
	if docker exec "$name-db" sh -c "$ping" >/dev/null 2>&1; then
		exit 0
	fi
	sleep 1
done

docker logs "$name-db" 2>&1 | tail -20 >&2
echo "Database $image did not start." >&2
exit 1
