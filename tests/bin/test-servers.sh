#!/bin/sh
# Start or stop the disposable database servers used by the test suite.
#
#   tests/bin/test-servers.sh start   # TiDB v8.5.1 + TiFlash (14000), TiDB v8.3 (14001),
#                                      # TiDB v8.5.1 without TiFlash (14002), MySQL 8.0 (13307)
#   tests/bin/test-servers.sh stop
#
# Data and logs live in $JET_AI_SEARCH_TEST_STATE (default ~/wp-tests-jet-ai-search/servers).
# Requires TiUP (~/.tiup/bin/tiup) and a mysqld 8.0 binary (MYSQLD_BIN, defaults to Local's bundled one).

set -e

STATE="${JET_AI_SEARCH_TEST_STATE:-$HOME/wp-tests-jet-ai-search/servers}"
TIUP="${TIUP_BIN:-$HOME/.tiup/bin/tiup}"
MYSQLD="${MYSQLD_BIN:-$HOME/Library/Application Support/Local/lightning-services/mysql-8.0.35+4/bin/darwin-arm64/bin/mysqld}"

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

case "$1" in
start)
	start_bg main "$TIUP" playground v8.5.1 --tag jet-ai-search-tests --db 1 --kv 1 --pd 1 --tiflash 1 --without-monitor --db.port 14000
	start_bg tidb83 "$TIUP" tidb:v8.3.0 -- -P 14001 --status 10081 --store unistore --path "$STATE/tidb83"
	start_bg tidb-no-tiflash "$TIUP" tidb:v8.5.1 -- -P 14002 --status 10082 --store unistore --path "$STATE/tidb85"
	if [ ! -d "$STATE/mysql8" ]; then
		"$MYSQLD" --initialize-insecure --datadir="$STATE/mysql8" > "$STATE/mysql8-init.log" 2>&1
	fi
	start_bg mysql8 "$MYSQLD" --datadir="$STATE/mysql8" --port=13307 --bind-address=127.0.0.1 --socket="$STATE/mysql8.sock" --mysqlx=OFF --pid-file="$STATE/mysql8.mysqld.pid"
	for port in 14001 14002 13307 14000; do wait_port $port 600; done
	echo "TiFlash may need another minute before the first table replica becomes available."
	;;
stop)
	for name in main tidb83 tidb-no-tiflash mysql8; do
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
