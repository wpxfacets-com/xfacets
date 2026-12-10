#!/usr/bin/env bash
# XFT-194 extension contracts in a NEW disposable WordPress/WooCommerce runtime, end to end.
#
#   XFT_INT_DIR=/scratch/new-dir XFT_INT_WP_SOURCE=/path/to/wordpress \
#   XFT_INT_SERVER_ROOT=/path/to/xfacets-server [XFT194_EVIDENCE_DIR=/path/to/dir] \
#   tests/integration/hook-contract/run.sh
#
# A thin wrapper around the facet-usage harness (../facet-usage/runtime.sh), which keeps sole
# ownership of the scratch directory, containers and their cleanup. In order:
#
#   1. refuses an existing XFT_INT_DIR or a busy web port, and records a resource inventory;
#   2. `runtime.sh up` (fresh MariaDB, Elasticsearch, real es-gateway, WordPress + WooCommerce);
#   3. links fixture-plugin.php into the runtime's mu-plugins (nowhere else);
#   4. starts `runtime.sh serve` in the background and remembers that one process;
#   5. `runtime.sh wp eval-file hook-contract.php` (PHP routes over HTTP, both engines);
#   6. hook-contract-browser.mjs in Chrome, on managed search and then on the WordPress engine
#      (skipped with XFT194_PHP_ONLY=1);
#   7. on any exit: stops only the recorded server process (after checking its command line),
#      then `runtime.sh down`, and records the inventory again.
#
# The exit status is non-zero when a check or the cleanup failed. A failed cleanup keeps the
# harness marker; `runtime.sh down` with the same XFT_INT_DIR completes it.

set -euo pipefail

HERE=$(cd -P "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)
RUNTIME="$HERE/../facet-usage/runtime.sh"
WEB_PORT=${XFT_INT_WEB_PORT:-19243}
PORTS="${XFT_INT_DB_PORT:-33141} ${XFT_INT_ES_PORT:-19241} ${XFT_INT_GW_PORT:-19242} $WEB_PORT"
OUT=${XFT194_EVIDENCE_DIR:-}
LABEL=xft141.int.runtime
SERVE_PID=
STARTED=0

fail() {
	echo "run.sh: $*" >&2
	exit 1
}

: "${XFT_INT_DIR:?Set XFT_INT_DIR to a new scratch path (see ../facet-usage/README.md).}"
: "${XFT_INT_WP_SOURCE:?Set XFT_INT_WP_SOURCE to a WordPress tree with WooCommerce.}"
: "${XFT_INT_SERVER_ROOT:?Set XFT_INT_SERVER_ROOT to the xfacets-server checkout (read only).}"
export XFT_INT_WEB_PORT=$WEB_PORT
[ -z "$OUT" ] || { mkdir -p "$OUT"; OUT=$(cd -P "$OUT" && pwd -P); export XFT194_EVIDENCE_DIR=$OUT; }

note() {
	echo "$*"
	[ -z "$OUT" ] || echo "$*" >>"$OUT/run.log"
}

# Containers of every harness runtime (by label), all container IDs, and the harness ports.
inventory() {
	local when=$1 file=/dev/null
	[ -z "$OUT" ] || file="$OUT/inventory-$when.txt"
	{
		echo "# $when $(date -u +%Y-%m-%dT%H:%M:%SZ)"
		echo "## containers labelled $LABEL"
		docker ps -a --filter "label=$LABEL" --format '{{.ID}} {{.Names}} {{.Status}} {{.Label "'"$LABEL"'"}}' || echo "(docker ps failed)"
		echo "## all container IDs"
		docker ps -aq --no-trunc | sort || echo "(docker ps failed)"
		echo "## listening harness ports"
		for port in $PORTS; do
			ss -ltnH "sport = :$port" | sed "s/^/$port /"
		done
		echo "## scratch"
		if [ -e "$XFT_INT_DIR" ]; then ls -A "$XFT_INT_DIR"; else echo "absent"; fi
	} >"$file" 2>&1 || true
}

# Stop the server this execution started: only that PID and its own worker children (php -S
# with PHP_CLI_SERVER_WORKERS forks them), and only while they still run our command.
stop_serve() {
	[ -n "$SERVE_PID" ] || return 0
	if kill -0 "$SERVE_PID" 2>/dev/null; then
		local args child workers
		args=$(ps -o args= -p "$SERVE_PID" || true)
		if [[ "$args" == *"127.0.0.1:$WEB_PORT"* || "$args" == *"runtime.sh serve"* ]]; then
			workers=$(pgrep -P "$SERVE_PID" || true)
			kill "$SERVE_PID"
			wait "$SERVE_PID" 2>/dev/null || true
			for child in $workers; do
				if kill -0 "$child" 2>/dev/null && [[ "$(ps -o args= -p "$child" || true)" == *"127.0.0.1:$WEB_PORT"* ]]; then
					kill "$child" || true
				fi
			done
			note "Stopped the HTTP server (PID $SERVE_PID, workers: ${workers//$'\n'/ })."
		else
			note "PID $SERVE_PID is no longer the HTTP server ($args); not signalled."
		fi
	fi
	SERVE_PID=
	for _ in $(seq 1 20); do
		[ -n "$(ss -ltnH "sport = :$WEB_PORT")" ] || return 0
		sleep 0.5
	done
	note "Port $WEB_PORT is still listening after the server was stopped."
	return 1
}

cleanup() {
	local status=$?
	trap - EXIT INT TERM
	stop_serve || status=1
	if [ -n "$OUT" ] && [ -f "$XFT_INT_DIR/state/debug.log" ]; then
		# PHP diagnostics of the run, before `down` removes them: distinct messages only (no stack
		# frames), with the runtime and plugin paths shortened.
		sed -E 's/^\[[^]]*\] //' "$XFT_INT_DIR/state/debug.log" \
			| grep -E '^PHP (Fatal error|Parse error|Warning|Notice|Deprecated|Recoverable)' \
			| sed -E "s#$XFT_INT_DIR#<runtime>#g; s#$(cd -P "$HERE/../../.." && pwd -P)#<plugin>#g" \
			| sort | uniq -c | sort -rn >"$OUT/debug-summary.txt" || true
	fi
	if [ "$STARTED" = 1 ]; then
		if "$RUNTIME" down; then
			note "Cleanup: runtime.sh down succeeded."
		else
			note "Cleanup FAILED: the marker in $XFT_INT_DIR is kept; rerun runtime.sh down."
			status=1
		fi
	fi
	inventory after
	exit "$status"
}

# --- Preflight ------------------------------------------------------------------------------
[ ! -e "$XFT_INT_DIR" ] && [ ! -L "$XFT_INT_DIR" ] || fail "$XFT_INT_DIR exists; use a new scratch path."
for port in $PORTS; do
	[ -z "$(ss -ltnH "sport = :$port")" ] || fail "Port $port is in use; choose other XFT_INT_*_PORT values."
done
for tool in docker wp mariadb rsync php node curl; do
	command -v "$tool" >/dev/null || fail "$tool is not installed."
done
for image in "${XFT_INT_DB_IMAGE:-mariadb:11.4}" "${XFT_INT_ES_IMAGE:-docker.elastic.co/elasticsearch/elasticsearch:8.19.17}" "${XFT_INT_PHP_IMAGE:-php:8.4-cli-bookworm}"; do
	# Never pulled: `docker create` would fetch a missing image.
	docker image inspect "$image" >/dev/null 2>&1 || fail "Image $image is not present locally; this wrapper does not pull."
done
inventory before

trap cleanup EXIT INT TERM
STARTED=1
"$RUNTIME" up

ln -s "$HERE/fixture-plugin.php" "$XFT_INT_DIR/wordpress/wp-content/mu-plugins/xft194-hook-contract.php"

serve_log=/dev/null
[ -z "$OUT" ] || serve_log="$OUT/serve.log"
"$RUNTIME" serve >"$serve_log" 2>&1 &
SERVE_PID=$!
for _ in $(seq 1 60); do
	curl -fsS -o /dev/null "http://127.0.0.1:$WEB_PORT/" 2>/dev/null && break
	kill -0 "$SERVE_PID" 2>/dev/null || fail "The HTTP server exited; see $serve_log."
	sleep 1
done
curl -fsS -o /dev/null "http://127.0.0.1:$WEB_PORT/" || fail "The HTTP server did not answer."

versions() {
	echo "wordpress=$("$RUNTIME" wp core version)"
	echo "woocommerce=$("$RUNTIME" wp plugin get woocommerce --field=version)"
	echo "xfacets=$("$RUNTIME" wp plugin get xfacets --field=version)"
	echo "theme=$("$RUNTIME" wp theme list --status=active --field=name) $("$RUNTIME" wp theme list --status=active --field=version)"
	echo "gateway_healthz=$(curl -fsS "http://127.0.0.1:${XFT_INT_GW_PORT:-19242}/healthz" | head -c 200)"
	echo "elasticsearch=$(curl -fsS "http://127.0.0.1:${XFT_INT_ES_PORT:-19241}/" | php -r 'echo json_decode(stream_get_contents(STDIN), true)["version"]["number"] ?? "?";')"
	echo "server_head=$(git -C "$XFT_INT_SERVER_ROOT" rev-parse HEAD 2>/dev/null || echo unknown)"
	echo "php_cli=$(php -r 'echo PHP_VERSION;') node=$(node --version) chrome=$("${XFT_INT_CHROME:-google-chrome}" --version)"
}
if [ -n "$OUT" ]; then versions >"$OUT/versions.txt"; else versions; fi

failed=0
note "== PHP routes (hook-contract.php)"
if [ -n "$OUT" ]; then
	"$RUNTIME" wp eval-file "$HERE/hook-contract.php" 2>&1 | tee "$OUT/php.log" || failed=1
else
	"$RUNTIME" wp eval-file "$HERE/hook-contract.php" || failed=1
fi

engines="managed wordpress"
# XFT194_PHP_ONLY=1 skips the browser (quick reruns of the PHP routes).
[ "${XFT194_PHP_ONLY:-0}" != 1 ] || engines=
for engine in $engines; do
	mode=elastic-search
	[ "$engine" = managed ] || mode=wp-query
	"$RUNTIME" wp eval "\$s = (array) get_option( 'xfacets_settings', array() ); \$s['general']['product']['filter_mode'] = '$mode'; update_option( 'xfacets_settings', \$s );"
	note "== Browser ($engine)"
	if [ -n "$OUT" ]; then
		node "$HERE/hook-contract-browser.mjs" "$engine" "$OUT" 2>&1 | tee "$OUT/browser-$engine.log" || failed=1
	else
		node "$HERE/hook-contract-browser.mjs" "$engine" || failed=1
	fi
done

[ "$failed" = 0 ] && note "All XFT-194 integration checks passed." || note "Some XFT-194 integration checks failed."
exit "$failed"
