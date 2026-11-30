#!/bin/sh
# Start or stop the disposable database servers used by the test suite. Plain local
# processes with their own data directories under $JET_AI_SEARCH_TEST_STATE.
# --no-defaults keeps any global my.cnf (for example Homebrew's) out of these servers.
#
#   tests/bin/test-servers.sh start   # MySQL 9 (13309, hosts the WordPress test install),
#                                      # MySQL 8.0 (13307) and MariaDB (13308) for probe checks
#   tests/bin/test-servers.sh start-mariadb-vector  # MariaDB 11.8 (13310)
#   tests/bin/test-servers.sh stop
#
# Binaries (override with the variables):
#   MYSQL9_BIN   default: Homebrew mysql@9.7 (keg-only)
#   MYSQL8_BIN   default: the MySQL 8.0 bundled with Local
#   MARIADB_BIN  default: Homebrew mariadb@10.11 (keg-only)
#   MARIADB_VECTOR_BIN  default: Homebrew mariadb@11.8 (keg-only)

set -e

STATE="${JET_AI_SEARCH_TEST_STATE:-$HOME/wp-tests-jet-ai-search/servers}"
MYSQL9="${MYSQL9_BIN:-/opt/homebrew/opt/mysql@9.7/bin/mysqld}"
MYSQL8="${MYSQL8_BIN:-$HOME/Library/Application Support/Local/lightning-services/mysql-8.0.35+4/bin/darwin-arm64/bin/mysqld}"
MARIADB="${MARIADB_BIN:-/opt/homebrew/opt/mariadb@10.11/bin/mariadbd}"
MARIADB_VECTOR="${MARIADB_VECTOR_BIN:-/opt/homebrew/opt/mariadb@11.8/bin/mariadbd}"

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

start_mariadb() { # name, binary, port
	name=$1; binary=$2; port=$3
	basedir=$(dirname "$(dirname "$binary")")
	if [ ! -x "$binary" ]; then
		echo "Missing MariaDB server binary: $binary" >&2
		return 1
	fi
	if [ ! -d "$STATE/$name" ]; then
		"$basedir/bin/mariadb-install-db" --no-defaults --basedir="$basedir" --datadir="$STATE/$name" --auth-root-authentication-method=normal > "$STATE/$name-init.log" 2>&1
	fi
	start_bg "$name" "$binary" --no-defaults --basedir="$basedir" --datadir="$STATE/$name" --port="$port" --bind-address=127.0.0.1 \
		--socket="$STATE/$name.sock" --pid-file="$STATE/$name.mysqld.pid"
}

case "$1" in
start)
	start_mysql mysql97 "$MYSQL9" 13309
	start_mysql mysql8 "$MYSQL8" 13307
	start_mariadb mariadb "$MARIADB" 13308
	for port in 13309 13307 13308; do wait_port $port 60; done
	;;
start-mariadb-vector)
	start_mariadb mariadb-vector "$MARIADB_VECTOR" 13310
	wait_port 13310 60
	;;
stop)
	for name in mysql97 mysql8 mariadb mariadb-vector; do
		if [ -f "$STATE/$name.pid" ]; then
			kill "$(cat "$STATE/$name.pid")" 2>/dev/null || true
			rm -f "$STATE/$name.pid"
			echo "$name stopped"
		fi
	done
	;;
*)
	echo "usage: $0 start|start-mariadb-vector|stop"; exit 1
	;;
esac
