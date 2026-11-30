#!/bin/sh
# Start or stop the disposable database servers used by the test suite. Plain local
# processes with their own data directories under $JET_AI_SEARCH_TEST_STATE.
# --no-defaults keeps any global my.cnf (for example Homebrew's) out of these servers.
#
#   tests/bin/test-servers.sh start   # MySQL 9 (13309, hosts the WordPress test install),
#                                      # MySQL 8.0 (13307) and MariaDB (13308) for probe checks
#   tests/bin/test-servers.sh stop
#
# Binaries (override with the variables):
#   MYSQL9_BIN   default: Homebrew mysql@9.7 (keg-only)
#   MYSQL8_BIN   default: the MySQL 8.0 bundled with Local
#   MARIADB_BIN  default: Homebrew mariadb@10.11 (keg-only)

set -e

STATE="${JET_AI_SEARCH_TEST_STATE:-$HOME/wp-tests-jet-ai-search/servers}"
MYSQL9="${MYSQL9_BIN:-/opt/homebrew/opt/mysql@9.7/bin/mysqld}"
MYSQL8="${MYSQL8_BIN:-$HOME/Library/Application Support/Local/lightning-services/mysql-8.0.35+4/bin/darwin-arm64/bin/mysqld}"
MARIADB="${MARIADB_BIN:-/opt/homebrew/opt/mariadb@10.11/bin/mariadbd}"

mkdir -p "$STATE"

start_bg() { # name, command...
	name=$1; shift
	if [ -f "$STATE/$name.pid" ] && kill -0 "$(cat "$STATE/$name.pid")" 2>/dev/null; then
		echo "$name already running"; return
	fi
	nohup "$@" > "$STATE/$name.log" 2>&1 &
	echo $! > "$STATE/$name.pid"
	echo "$name started (log: $STATE/$name.log)"
}

wait_port() { # port, seconds
	i=0
	while ! nc -z 127.0.0.1 "$1" 2>/dev/null; do
		i=$((i + 1)); [ "$i" -gt "$2" ] && { echo "port $1 did not open"; return 1; }
		sleep 1
	done
}

start_mysql() { # name, binary, port
	if [ ! -d "$STATE/$1" ]; then
		"$2" --no-defaults --initialize-insecure --datadir="$STATE/$1" > "$STATE/$1-init.log" 2>&1
	fi
	start_bg "$1" "$2" --no-defaults --datadir="$STATE/$1" --port="$3" --bind-address=127.0.0.1 \
		--socket="$STATE/$1.sock" --mysqlx=OFF --pid-file="$STATE/$1.mysqld.pid"
}

case "$1" in
start)
	start_mysql mysql97 "$MYSQL9" 13309
	start_mysql mysql8 "$MYSQL8" 13307
	if [ ! -d "$STATE/mariadb" ]; then
		"$(dirname "$MARIADB")/mariadb-install-db" --no-defaults --basedir="$(dirname "$(dirname "$MARIADB")")" --datadir="$STATE/mariadb" --auth-root-authentication-method=normal > "$STATE/mariadb-init.log" 2>&1
	fi
	start_bg mariadb "$MARIADB" --no-defaults --datadir="$STATE/mariadb" --port=13308 --bind-address=127.0.0.1 \
		--socket="$STATE/mariadb.sock" --pid-file="$STATE/mariadb.mysqld.pid"
	for port in 13309 13307 13308; do wait_port $port 60; done
	;;
stop)
	for name in mysql97 mysql8 mariadb; do
		if [ -f "$STATE/$name.pid" ]; then
			kill "$(cat "$STATE/$name.pid")" 2>/dev/null || true
			rm -f "$STATE/$name.pid"
			echo "$name stopped"
		fi
	done
	;;
*)
	echo "usage: $0 start|stop"; exit 1
	;;
esac
