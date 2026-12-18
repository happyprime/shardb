#!/usr/bin/env bash
# Runs the test suite across PHP, database, and WordPress versions with bin/test.sh.
#
#   bin/matrix.sh [--all] [--jobs N]
#
# By default it runs four combinations that cover every PHP version, every database, and both
# WordPress versions. --all runs every combination (48). --jobs runs N combinations at once
# (default 2). Logs go to $TMPDIR/shardb-matrix-<pid>/. Exits non-zero when any combination fails.
#
# Override the lists with SHARDB_PHP, SHARDB_DBS, and SHARDB_WPS (space-separated), for example
# SHARDB_DBS="mysql:8.4.6 mariadb:11" to use images already pulled.
set -euo pipefail

all=0
jobs=2
while [[ $# -gt 0 ]]; do
	case "$1" in
	--all) all=1; shift ;;
	--jobs) jobs=$2; shift 2 ;;
	-h | --help) sed -n '2,12p' "$0"; exit 0 ;;
	*) echo "Unknown argument: $1" >&2; exit 2 ;;
	esac
done

repo=$(cd "$(dirname "$0")/.." && pwd)
read -r -a phps <<<"${SHARDB_PHP:-8.2 8.3 8.4 8.5}"
read -r -a dbs <<<"${SHARDB_DBS:-mysql:8.0 mysql:8.4 mysql:9.7 mariadb:11.8 mariadb:12.3 mariadb:13.1}"
read -r -a wps <<<"${SHARDB_WPS:-6.9 7.2}"

combos=()
if [[ $all -eq 1 ]]; then
	for php in "${phps[@]}"; do
		for db in "${dbs[@]}"; do
			for wp in "${wps[@]}"; do
				combos+=("$php $db $wp")
			done
		done
	done
else
	# Pair the lists by position, wrapping the shorter ones.
	n=${#phps[@]}
	(( ${#dbs[@]} > n )) && n=${#dbs[@]}
	for (( i = 0; i < n; i++ )); do
		combos+=("${phps[i % ${#phps[@]}]} ${dbs[i % ${#dbs[@]}]} ${wps[i % ${#wps[@]}]}")
	done
fi

logs="${TMPDIR:-/tmp}/shardb-matrix-$$"
mkdir -p "$logs"

run() {
	local php=$1 db=$2 wp=$3
	local log="$logs/php$php-${db//:/-}-wp$wp.log"
	if "$repo/bin/test.sh" --php "$php" --db "$db" --wp "$wp" >"$log" 2>&1; then
		echo "PASS php $php  $db  wp $wp"
	else
		echo "FAIL php $php  $db  wp $wp  ($log)"
	fi
}

results="$logs/results.txt"
: >"$results"
# Batches rather than `wait -n`, which macOS's bash 3.2 lacks.
running=0
for combo in "${combos[@]}"; do
	# shellcheck disable=SC2086
	run $combo >>"$results" &
	((++running))
	if (( running >= jobs )); then
		wait
		running=0
	fi
done
wait

sort "$results"
echo "Logs: $logs"
! grep -q '^FAIL' "$results"
