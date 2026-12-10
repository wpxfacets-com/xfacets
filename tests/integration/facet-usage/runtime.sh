#!/usr/bin/env bash
# Disposable runtime for the facet-usage WordPress integration harness.
#
# It builds, in one scratch directory, a WordPress + WooCommerce (Action Scheduler) site that
# loads this plugin checkout, a throwaway MariaDB and Elasticsearch, and the real es-gateway
# application in a container that shares the Elasticsearch network namespace, so the gateway's
# fixed http://127.0.0.1:9200 transport and default lock/state paths work unchanged.
#
#   XFT_INT_DIR=/scratch/new-dir XFT_INT_WP_SOURCE=/path/to/wordpress \
#   XFT_INT_SERVER_ROOT=/path/to/xfacets-server tests/integration/facet-usage/runtime.sh up
#   XFT_INT_DIR=/scratch/new-dir tests/integration/facet-usage/runtime.sh popular
#   XFT_INT_DIR=/scratch/new-dir tests/integration/facet-usage/runtime.sh down
#
# Ownership. `up` only claims a new or empty directory and first writes an ownership marker there.
# The marker is plain `key=value` data, parsed strictly and never sourced. It records the
# directory's canonical path, a random runtime ID and the full ID of every container this runtime
# creates, before that container starts. Each container also carries the runtime ID as a label.
# `down`, and the cleanup of a failed `up`, remove only containers that are both recorded in a
# valid marker and labelled with its runtime ID, then the directory contents, then the marker.
# Anything else is refused before any destructive operation. A failed cleanup exits non-zero and
# keeps the marker, so the same `down` can be repeated. See README.md.

set -euo pipefail

cmd=${1:-}
HARNESS_DIR=$(cd -P "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)
PLUGIN_ROOT=$(cd -P "$HARNESS_DIR/../../.." && pwd -P)
PREFIX=${XFT_INT_PREFIX:-xft141-int}
DB_PORT=${XFT_INT_DB_PORT:-33141}
ES_PORT=${XFT_INT_ES_PORT:-19241}
GW_PORT=${XFT_INT_GW_PORT:-19242}
ES_IMAGE=${XFT_INT_ES_IMAGE:-docker.elastic.co/elasticsearch/elasticsearch:8.19.17}
DB_IMAGE=${XFT_INT_DB_IMAGE:-mariadb:11.4}
PHP_IMAGE=${XFT_INT_PHP_IMAGE:-php:8.4-cli-bookworm}
DB_PASSWORD=synthetic-xft141-db

MARKER_NAME=.xft141-int-runtime
MARKER_HEADER='xft141-int-runtime v1'
LABEL=xft141.int.runtime

SCRATCH=
MARKER=
RUNTIME_ID=
M_PATH=
M_CREATED_DIR=
M_CONTAINERS=()

fail() {
	echo "runtime.sh: $*" >&2
	exit 1
}

# Canonical absolute path of existing directory $1.
canonical_dir() {
	(cd -P -- "$1" 2>/dev/null && pwd -P)
}

# True when path $1 equals $2, or one contains the other.
overlaps() {
	local a=${1%/} b=${2%/}
	[ "$a" = "$b" ] || [[ "$a/" == "$b/"* ]] || [[ "$b/" == "$a/"* ]]
}

# Resolve XFT_INT_DIR to a canonical scratch path and refuse anything that is not safe to own.
# The final component is never followed: a symlink there is refused, not resolved.
resolve_scratch() {
	local raw=${XFT_INT_DIR:-} parent base path root
	[ -n "$raw" ] || fail "Set XFT_INT_DIR to a new scratch directory outside every repository."
	[[ "$raw" == /* ]] || fail "XFT_INT_DIR must be an absolute path."
	raw=${raw%/}
	base=$(basename -- "$raw")
	case "$base" in '' | . | ..) fail "XFT_INT_DIR has no usable final component." ;; esac
	[ ! -L "$raw" ] || fail "$raw is a symlink; refusing to use it as a scratch directory."
	parent=$(canonical_dir "$(dirname -- "$raw")") || fail "The parent of $raw does not exist."
	path="${parent%/}/$base"

	case "$path" in
		/bin | /boot | /dev | /etc | /home | /lib | /lib64 | /media | /mnt | /opt | /proc | /root | /run | /sbin | /srv | /sys | /tmp | /usr | /var | /var/tmp | /var/lib)
			fail "$path is a protected system directory." ;;
	esac
	[ "$(printf '%s' "$path" | tr -cd '/' | wc -c)" -ge 2 ] || fail "$path is too close to the filesystem root."
	for root in "${HOME:-/}" "$PLUGIN_ROOT" "${XFT_INT_WP_SOURCE:-}" "${XFT_INT_SERVER_ROOT:-}"; do
		[ -n "$root" ] && [ -d "$root" ] || continue
		root=$(canonical_dir "$root")
		if [ "$root" = "${HOME:+$(canonical_dir "$HOME")}" ]; then
			# Inside HOME is fine; HOME itself or anything containing it is not.
			[ "$path" != "$root" ] && [[ "$root/" != "$path/"* ]] || fail "$path is or contains the home directory."
		elif overlaps "$path" "$root"; then
			fail "$path overlaps the protected tree $root."
		fi
	done
	if git -C "$parent" rev-parse --is-inside-work-tree >/dev/null 2>&1; then
		fail "$path would be inside a Git working tree."
	fi

	SCRATCH=$path
	MARKER="$SCRATCH/$MARKER_NAME"
}

# Validate the ownership marker of SCRATCH as data. Prints the reason and returns 1 on failure.
read_marker() {
	local line lineno=0 me
	M_PATH= RUNTIME_ID= M_CREATED_DIR= M_CONTAINERS=()
	me=$(id -u)
	[ -d "$SCRATCH" ] && [ ! -L "$SCRATCH" ] || { echo "not a directory"; return 1; }
	[ -f "$MARKER" ] && [ ! -L "$MARKER" ] || { echo "no ownership marker"; return 1; }
	[ "$(stat -c %u -- "$SCRATCH")" = "$me" ] && [ "$(stat -c %u -- "$MARKER")" = "$me" ] || { echo "owned by another user"; return 1; }
	[ "$(stat -c %s -- "$MARKER")" -le 4096 ] || { echo "marker too large"; return 1; }
	while IFS= read -r line || [ -n "$line" ]; do
		lineno=$((lineno + 1))
		if [ "$lineno" -eq 1 ]; then
			[ "$line" = "$MARKER_HEADER" ] || { echo "unknown marker format"; return 1; }
			continue
		fi
		case "$line" in
			path=/*) [ -z "$M_PATH" ] || { echo "duplicate path"; return 1; }; M_PATH=${line#path=} ;;
			runtime_id=*)
				[ -z "$RUNTIME_ID" ] || { echo "duplicate runtime_id"; return 1; }
				RUNTIME_ID=${line#runtime_id=}
				[[ "$RUNTIME_ID" =~ ^[0-9a-f]{32}$ ]] || { echo "malformed runtime_id"; return 1; } ;;
			created_dir=0 | created_dir=1)
				[ -z "$M_CREATED_DIR" ] || { echo "duplicate created_dir"; return 1; }
				M_CREATED_DIR=${line#created_dir=} ;;
			container=*)
				[[ "${line#container=}" =~ ^(db|es|gateway):[0-9a-f]{64}$ ]] || { echo "malformed container record"; return 1; }
				M_CONTAINERS+=("${line#container=}") ;;
			*) echo "unexpected marker line $lineno"; return 1 ;;
		esac
	done <"$MARKER"
	[ -n "$M_PATH" ] && [ -n "$RUNTIME_ID" ] && [ -n "$M_CREATED_DIR" ] || { echo "incomplete marker"; return 1; }
	[ "$M_PATH" = "$SCRATCH" ] || { echo "marker belongs to $M_PATH"; return 1; }
}

# The full ID of the recorded container with role $1, or nothing.
container_id() {
	local record
	for record in ${M_CONTAINERS[@]+"${M_CONTAINERS[@]}"}; do
		[ "${record%%:*}" = "$1" ] && printf '%s\n' "${record#*:}" && return 0
	done
	return 1
}

# Create a labelled container, record its ID in the marker, then start it.
start_container() {
	local role=$1 id
	shift
	id=$(docker create --label "$LABEL=$RUNTIME_ID" --name "$PREFIX-$role-${RUNTIME_ID:0:12}" "$@") || return 1
	[[ "$id" =~ ^[0-9a-f]{64}$ ]] || { echo "runtime.sh: unexpected container ID from docker create" >&2; return 1; }
	printf 'container=%s:%s\n' "$role" "$id" >>"$MARKER"
	M_CONTAINERS+=("$role:$id")
	docker start "$id" >/dev/null
}

# Remove one recorded container, but only if Docker confirms it carries this runtime's label.
remove_container() {
	local role=$1 id=$2 out
	if ! out=$(docker container inspect --format "{{index .Config.Labels \"$LABEL\"}}" "$id" 2>&1); then
		if [[ "$out" == *"No such"* ]]; then
			echo "The $role container is already gone."
			return 0
		fi
		echo "runtime.sh: cannot inspect the $role container $id: $out" >&2
		return 1
	fi
	if [ "$out" != "$RUNTIME_ID" ]; then
		echo "runtime.sh: container $id does not carry this runtime's label; it was not removed." >&2
		return 1
	fi
	docker rm -f "$id" >/dev/null || { echo "runtime.sh: removing the $role container $id failed." >&2; return 1; }
}

# Remove everything a validated marker owns. On any failure the marker stays for a retry.
teardown() {
	local record failed=0
	if [ "${#M_CONTAINERS[@]}" -gt 0 ]; then
		if ! docker version >/dev/null 2>&1; then
			echo "runtime.sh: Docker is unavailable; nothing was removed. Retry down when Docker is back." >&2
			return 1
		fi
		for record in "${M_CONTAINERS[@]}"; do
			remove_container "${record%%:*}" "${record#*:}" || failed=1
		done
	fi
	if [ "$failed" -ne 0 ]; then
		echo "runtime.sh: cleanup is incomplete; $SCRATCH and its marker are kept. Retry down." >&2
		return 1
	fi
	find "$SCRATCH" -mindepth 1 -maxdepth 1 ! -name "$MARKER_NAME" -exec rm -rf -- {} + \
		|| { echo "runtime.sh: removing files from $SCRATCH failed; the marker is kept." >&2; return 1; }
	rm -f -- "$MARKER" || return 1
	if [ "$M_CREATED_DIR" = 1 ]; then
		rmdir -- "$SCRATCH" || return 1
	fi
}

wp_cli() {
	wp --path="$SCRATCH/wordpress" "$@"
}

wait_for() {
	local label=$1 url=$2 tries=${3:-90}
	for _ in $(seq 1 "$tries"); do
		if curl -fsS -o /dev/null "$url" 2>/dev/null; then
			return 0
		fi
		sleep 1
	done
	echo "Timed out waiting for $label at $url" >&2
	return 1
}

# Undo a failed `up`: only what this execution recorded.
cleanup_failed_up() {
	local status=$?
	trap - EXIT
	if [ "$status" -ne 0 ]; then
		echo "runtime.sh: up failed; removing only this runtime's resources." >&2
		teardown || echo "runtime.sh: recovery metadata kept in $MARKER." >&2
	fi
	exit "$status"
}

up() {
	: "${XFT_INT_WP_SOURCE:?Set XFT_INT_WP_SOURCE to a WordPress tree with wp-content/plugins/woocommerce}"
	: "${XFT_INT_SERVER_ROOT:?Set XFT_INT_SERVER_ROOT to the xfacets-server checkout}"
	local gateway="$XFT_INT_SERVER_ROOT/services/es-gateway" created_dir=1 wp_dir state_dir
	[ -d "$gateway/vendor" ] || fail "The gateway has no vendor/ directory: $gateway"
	[ -d "$XFT_INT_WP_SOURCE/wp-content/plugins/woocommerce" ] || fail "No WooCommerce in $XFT_INT_WP_SOURCE"
	resolve_scratch

	if [ -e "$SCRATCH" ] || [ -L "$SCRATCH" ]; then
		[ -d "$SCRATCH" ] || fail "$SCRATCH exists and is not a directory."
		[ -z "$(ls -A -- "$SCRATCH")" ] || fail "$SCRATCH is not empty. Choose a new scratch path; the harness never claims existing data."
		[ "$(stat -c %u -- "$SCRATCH")" = "$(id -u)" ] || fail "$SCRATCH belongs to another user."
		created_dir=0
	else
		mkdir -m 700 -- "$SCRATCH" || fail "Could not create $SCRATCH."
	fi
	RUNTIME_ID=$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')
	M_CREATED_DIR=$created_dir
	(set -C && printf '%s\npath=%s\nruntime_id=%s\ncreated_dir=%s\n' "$MARKER_HEADER" "$SCRATCH" "$RUNTIME_ID" "$created_dir" >"$MARKER") \
		|| fail "Could not write the ownership marker in $SCRATCH."
	trap cleanup_failed_up EXIT

	wp_dir="$SCRATCH/wordpress"
	state_dir="$SCRATCH/state"
	mkdir -p "$wp_dir" "$state_dir"

	# A fresh signing key per runtime. Only the public half reaches the gateway container.
	php -r '
		$pair = sodium_crypto_sign_keypair();
		$b64 = static fn( string $v ): string => rtrim( strtr( base64_encode( $v ), "+/", "-_" ), "=" );
		file_put_contents( $argv[1], json_encode( array( "kid" => "xft141-int", "secret" => $b64( sodium_crypto_sign_secretkey( $pair ) ) ) ) );
		file_put_contents( $argv[2], json_encode( array( "xft141-int" => $b64( sodium_crypto_sign_publickey( $pair ) ) ) ) );
	' "$state_dir/issuer.json" "$state_dir/public-keys.json"
	chmod 600 "$state_dir/issuer.json"
	echo '{}' >"$state_dir/boundary.json"
	: >"$state_dir/http.jsonl"

	start_container db \
		-e MARIADB_ROOT_PASSWORD="$DB_PASSWORD" -e MARIADB_DATABASE=xft141 \
		-e MARIADB_USER=xft141 -e MARIADB_PASSWORD="$DB_PASSWORD" \
		--tmpfs /var/lib/mysql -p "127.0.0.1:$DB_PORT:3306" "$DB_IMAGE"
	start_container es \
		-e discovery.type=single-node -e xpack.security.enabled=false \
		-e ES_JAVA_OPTS="-Xms512m -Xmx512m" \
		-p "127.0.0.1:$ES_PORT:9200" -p "127.0.0.1:$GW_PORT:8080" "$ES_IMAGE"
	wait_for Elasticsearch "http://127.0.0.1:$ES_PORT/_cluster/health?wait_for_status=yellow&timeout=1s" 120

	start_container gateway --network "container:$(container_id es)" \
		-e XFS_GATEWAY_CACHE_SERVER_ID=516 \
		-e XFS_GATEWAY_PUBLIC_KEYS_JSON="$(cat "$state_dir/public-keys.json")" \
		-e XFS_GATEWAY_ELASTICSEARCH_USERNAME=xfs_gateway \
		-e XFS_GATEWAY_ELASTICSEARCH_PASSWORD=synthetic-password-123456789 \
		-e PHP_CLI_SERVER_WORKERS=4 \
		-v "$gateway:/srv/es-gateway:ro" -v "$HARNESS_DIR:/srv/harness:ro" -v "$state_dir:/srv/state:ro" \
		"$PHP_IMAGE" sh -c 'mkdir -p /var/lib/xfacets-es-gateway && exec php -S 0.0.0.0:8080 -t /srv/es-gateway/public /srv/harness/gateway-router.php'
	wait_for gateway "http://127.0.0.1:$GW_PORT/healthz" 60

	# WordPress core and WooCommerce are copied, never linked, so nothing here can write into the
	# source tree. The plugin under test is linked so the harness always runs the current checkout.
	# Core files only: never the source site's configuration, database dumps, VCS data or content.
	rsync -a --exclude='/wp-config.php' --include='/wp-admin/***' --include='/wp-includes/***' \
		--include='/*.php' --exclude='*' "$XFT_INT_WP_SOURCE/" "$wp_dir/"
	mkdir -p "$wp_dir/wp-content/plugins" "$wp_dir/wp-content/mu-plugins" "$wp_dir/wp-content/uploads"
	cp -a "$XFT_INT_WP_SOURCE/wp-content/plugins/woocommerce" "$wp_dir/wp-content/plugins/"
	ln -s "$PLUGIN_ROOT" "$wp_dir/wp-content/plugins/xfacets"
	ln -s "$HARNESS_DIR/network-boundary.php" "$wp_dir/wp-content/mu-plugins/xft141-network-boundary.php"

	for _ in $(seq 1 60); do
		mariadb -h 127.0.0.1 -P "$DB_PORT" -u xft141 -p"$DB_PASSWORD" -e 'SELECT 1' xft141 >/dev/null 2>&1 && break
		sleep 1
	done
	wp_cli config create --dbname=xft141 --dbuser=xft141 --dbpass="$DB_PASSWORD" \
		--dbhost="127.0.0.1:$DB_PORT" --dbprefix=xft_ --skip-check --quiet
	wp_cli config set WP_ENVIRONMENT_TYPE local --quiet
	wp_cli config set WP_DEBUG true --raw --quiet
	wp_cli config set WP_DEBUG_LOG "$state_dir/debug.log" --quiet
	wp_cli config set WP_DEBUG_DISPLAY false --raw --quiet
	wp_cli config set DISABLE_WP_CRON true --raw --quiet
	wp_cli config set WP_HTTP_BLOCK_EXTERNAL true --raw --quiet
	# Only the loopback gateway origin passes; network-boundary.php refuses every other host.
	wp_cli config set WP_ACCESSIBLE_HOSTS 127.0.0.1 --quiet
	wp_cli config set XFACETS_API_BASE 'https://control-plane.xft141.invalid/wp-json/xfacets/v1.0' --quiet
	wp_cli config set XFT_INT_STATE_DIR "$state_dir" --quiet
	wp_cli config set XFT_INT_GATEWAY_ORIGIN "http://127.0.0.1:$GW_PORT" --quiet
	wp_cli config set XFT_INT_SERVER_ROOT "$XFT_INT_SERVER_ROOT" --quiet

	wp_cli core install --url=http://xft141.localhost --title='XFT-141 integration' \
		--admin_user=xft141-admin --admin_password=synthetic-admin-password \
		--admin_email=admin@xft141.invalid --skip-email --quiet
	wp_cli plugin activate woocommerce --quiet
	wp_cli plugin activate xfacets --quiet
	trap - EXIT
	echo "Runtime $RUNTIME_ID ready in $SCRATCH"
}

down() {
	local reason
	resolve_scratch
	if [ ! -e "$SCRATCH" ] && [ ! -L "$SCRATCH" ]; then
		echo "No runtime at $SCRATCH; nothing was removed."
		return 0
	fi
	reason=$(read_marker) || fail "$SCRATCH is not a runtime owned by this harness ($reason); nothing was removed."
	read_marker >/dev/null
	teardown || exit 1
	echo "Runtime $RUNTIME_ID removed"
}

# `test` and `wp` operate only on a runtime this harness owns.
require_runtime() {
	local reason
	resolve_scratch
	reason=$(read_marker) || fail "$SCRATCH is not a runtime owned by this harness ($reason)."
	read_marker >/dev/null
}

case "$cmd" in
	up) up ;;
	down) down ;;
	popular)
		# Local Popular Facets against the runtime's MariaDB; needs no gateway and makes no request.
		require_runtime
		wp_cli eval-file "$HARNESS_DIR/popular.php"
		;;
	shared-form)
		# One shared form, two categories, two orders; local, no gateway needed.
		require_runtime
		wp_cli eval-file "$HARNESS_DIR/shared-form.php"
		;;
	order)
		require_runtime
		wp_cli eval-file "$HARNESS_DIR/order.php"
		;;
	search-fields)
		# XFT-169 per-input search fields and matching modes; managed (gateway sync) and fallback.
		require_runtime
		wp_cli eval-file "$HARNESS_DIR/search-fields.php"
		;;
	serve)
		# Serve the runtime over HTTP for the browser scenarios (browser.mjs). Foreground; stop it
		# with Ctrl-C or by killing the process. Copies one theme from XFT_INT_WP_SOURCE, since
		# `up` copies none, links the HTTP server shim (http-server.php) and points the runtime's
		# home/siteurl at the server.
		require_runtime
		: "${XFT_INT_WP_SOURCE:?Set XFT_INT_WP_SOURCE to the WordPress tree the theme is copied from}"
		theme=${XFT_INT_THEME:-generatepress}
		[[ "$theme" =~ ^[a-z0-9-]+$ ]] || fail "Invalid theme slug: $theme"
		wp_root="$SCRATCH/wordpress"
		if [ ! -d "$wp_root/wp-content/themes/$theme" ]; then
			[ -d "$XFT_INT_WP_SOURCE/wp-content/themes/$theme" ] || fail "No theme $theme in $XFT_INT_WP_SOURCE"
			mkdir -p "$wp_root/wp-content/themes"
			cp -a "$XFT_INT_WP_SOURCE/wp-content/themes/$theme" "$wp_root/wp-content/themes/"
		fi
		ln -sfn "$HARNESS_DIR/http-server.php" "$wp_root/wp-content/mu-plugins/xft142-http-server.php"
		wp_cli theme activate "$theme" --quiet
		# Asset and REST URLs derive from these before any plugin loads, so the runtime's own
		# database is pointed at the loopback server.
		wp_cli option update home "http://127.0.0.1:${XFT_INT_WEB_PORT:-19243}" --quiet
		wp_cli option update siteurl "http://127.0.0.1:${XFT_INT_WEB_PORT:-19243}" --quiet
		PHP_CLI_SERVER_WORKERS=4 exec php -S "127.0.0.1:${XFT_INT_WEB_PORT:-19243}" -t "$wp_root"
		;;
	wp)
		shift
		require_runtime
		wp_cli "$@"
		;;
	*) echo "usage: $0 up|popular|shared-form|order|search-fields|serve|wp <args>|down" >&2; exit 2 ;;
esac
