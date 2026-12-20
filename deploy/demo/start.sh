#!/usr/bin/env bash
# Starts the database, then Apache. If either stops, the container stops and is restarted.
set -euo pipefail
export PORT="${PORT:-10000}"
echo "Listen ${PORT}" > /etc/apache2/ports.conf

mkdir -p /run/mysqld && chown mysql:mysql /run/mysqld
mariadbd --user=mysql &
for _ in $(seq 60); do mariadb-admin ping --silent 2>/dev/null && break; sleep 1; done
mariadb-admin ping --silent

apache2-foreground &
trap 'kill -TERM $(jobs -p) 2>/dev/null; wait' TERM INT
wait -n
