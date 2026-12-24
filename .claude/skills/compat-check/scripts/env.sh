#!/usr/bin/env bash
# Prepare, inspect and clean up a compatibility check of payjp-for-wc on the
# wp-env development site, with the PAY.JP API answered by a local stub.
#
# Usage: COMPAT_RUN_DIR=<dir outside the repo> env.sh <command> [args]
#   preflight          report the site and anything an earlier check left (changes nothing)
#   setup              create the fixtures, install the stub, check over HTTP that the URL is this
#                      site, record the baseline
#   stub               install the stub again (3 hours after it is copied, it fails PAY.JP requests)
#   check [section...] check over HTTP that the URL is this site, run check.js (all | admin order
#                      resubmit shortcode customer), summarize it and show the PHP errors debug.log got meanwhile
#   orders             list the orders the check created
#   webhook            probe the webhook endpoint without a valid token (expects 401)
#   log                debug.log lines and WooCommerce log entries since setup
#   cleanup [--markers-only]
#                      remove the stub and what the check created, restore the product and the admin order.
#                      Without a usable state.env it goes by the markers only, and stops if the site holds
#                      a run token: another check may be using it. --markers-only goes ahead anyway.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/../../../.." && pwd)"
PLUGIN_IN_CONTAINER="/var/www/html/wp-content/plugins/payjp-for-wc"
TASKS_IN_CONTAINER="$PLUGIN_IN_CONTAINER/.claude/skills/compat-check/scripts/wp-tasks.php"
STUB_IN_CONTAINER="$PLUGIN_IN_CONTAINER/.claude/skills/compat-check/scripts/payjp-api-stub.php"
MU_STUB="wp-content/mu-plugins/zz-compat-check-payjp-stub.php"

# Markers. payjp-api-stub.php uses the compatcheck_ prefixes and the [compat-check-stub] tag.
GUEST_EMAIL="compat-check@example.invalid"
CUSTOMER_LOGIN="compatcheck"
CUSTOMER_EMAIL="compat-check-user@example.invalid"
PAGE_SLUG="compat-check-classic-checkout"
STUB_TAG="[compat-check-stub]"
PROBE_TRANSIENT="compatcheck_site_probe"
RUN_OPTION="compatcheck_run_token" # wp-tasks.php COMPAT_CHECK_RUN_OPTION

# Screenshots and the customer password go to COMPAT_RUN_DIR, so it must be outside the
# repository: the repository is the plugin directory the dev site serves.
RUN_DIR="${COMPAT_RUN_DIR:-}"
case "$RUN_DIR" in
	/*) ;;
	*)
		echo "Set COMPAT_RUN_DIR to an absolute path outside the repository (for example the session scratchpad)." >&2
		exit 2
		;;
esac
outside_repo() {
	case "$1" in
		"$REPO_ROOT" | "$REPO_ROOT"/* | "$REPO_REAL" | "$REPO_REAL"/*) return 1 ;;
	esac
}
REPO_REAL="$(cd "$REPO_ROOT" && pwd -P)"
outside_repo "$RUN_DIR" || { echo "COMPAT_RUN_DIR must be outside the repository." >&2; exit 2; }
mkdir -p "$RUN_DIR"
RUN_DIR="$(cd "$RUN_DIR" && pwd -P)"
outside_repo "$RUN_DIR" || { echo "COMPAT_RUN_DIR must be outside the repository (it resolves into it)." >&2; exit 2; }
STATE="$RUN_DIR/state.env"
STATE_NEW="$RUN_DIR/state.new.env"
# One setup at a time per run directory: state.new.env and wc-logs.before are shared by every setup there.
SETUP_LOCK="$RUN_DIR/setup.lock"
BASELINE_LOGS="$RUN_DIR/wc-logs.before"

die() {
	echo "env.sh: $*" >&2
	exit 1
}

# The wp-env CLI container that mounts this repository as the payjp-for-wc plugin.
find_cli() {
	local name src found=""
	for name in $(docker ps --format '{{.Names}}' | grep -- '-cli-1$' | grep -v -- '-tests-cli-1$' || true); do
		src="$(docker inspect -f '{{range .Mounts}}{{if eq .Destination "'"$PLUGIN_IN_CONTAINER"'"}}{{.Source}}{{end}}{{end}}' "$name")"
		if [ "${src#/host_mnt}" = "$REPO_ROOT" ]; then
			[ -z "$found" ] || die "more than one running CLI container mounts $REPO_ROOT ($found, $name)."
			found="$name"
		fi
	done
	[ -n "$found" ] || die "no running wp-env CLI container mounts $REPO_ROOT. Run npm run env:start."
	echo "$found"
}

CLI="$(find_cli)"

# No -i: with stdin attached, docker exec would read the rest of a while-read loop's input.
wpc() {
	docker exec "$CLI" wp "$@"
}

csh() {
	docker exec "$CLI" sh -c "$1"
}

tasks() {
	wpc eval-file "$TASKS_IN_CONTAINER" "$@"
}

# KEY=VALUE from a preflight or setup output.
field() {
	sed -n "s/^$1=//p" | head -n 1
}

urldecode() {
	python3 -c 'import sys, urllib.parse; print(urllib.parse.unquote(sys.argv[1]))' "$1"
}

# state.env is data, never sourced: its values come from the site (home URL, log paths,
# order meta), and a value such as $(...) would run on this machine. Only the keys below
# are read, each checked against what it may hold, and the markers must equal the constants.
STATE_KEYS="CLI_CONTAINER RUN_TOKEN BASE_URL DEBUG_LOG DEBUG_LOG_LINES WC_LOG_DIR STARTED_AT PRODUCT_ID PRODUCT_TOTAL_SALES PRODUCT_STOCK PRODUCT_STOCK_STATUS PAGE_ID CUSTOMER_ID ADMIN_ORDER_ID ADMIN_ORDER_EDIT_LOCK SESSIONS_MAX_ID MAILS_MAX_ID LOOKUP_MAX_ID"
STATE_MARKERS="GUEST_EMAIL CUSTOMER_LOGIN CUSTOMER_EMAIL PAGE_SLUG"

state_value_ok() {
	local key="$1" value="$2"
	case "$key" in
		CLI_CONTAINER) [ "$value" = "$CLI" ] ;;
		RUN_TOKEN) [[ "$value" =~ ^[0-9a-f]{32}$ ]] ;;
		BASE_URL) [[ "$value" =~ ^https?://[A-Za-z0-9.:/_-]+$ ]] ;;
		DEBUG_LOG | WC_LOG_DIR) [[ "$value" =~ ^(/[A-Za-z0-9/._-]*)?$ ]] ;;
		DEBUG_LOG_LINES | PRODUCT_ID | PRODUCT_TOTAL_SALES | PAGE_ID | CUSTOMER_ID | SESSIONS_MAX_ID) [[ "$value" =~ ^[0-9]+$ ]] ;;
		ADMIN_ORDER_ID | MAILS_MAX_ID | LOOKUP_MAX_ID) [[ "$value" =~ ^[0-9]*$ ]] ;;
		PRODUCT_STOCK) [[ "$value" =~ ^(-?[0-9]+(\.[0-9]+)?)?$ ]] ;;
		PRODUCT_STOCK_STATUS) [[ "$value" =~ ^[a-z_-]*$ ]] ;;
		ADMIN_ORDER_EDIT_LOCK) [[ "$value" =~ ^([0-9]+:[0-9]+)?$ ]] ;;
		STARTED_AT) [[ "$value" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$ ]] ;;
		GUEST_EMAIL) [ "$value" = "$GUEST_EMAIL" ] ;;
		CUSTOMER_LOGIN) [ "$value" = "$CUSTOMER_LOGIN" ] ;;
		CUSTOMER_EMAIL) [ "$value" = "$CUSTOMER_EMAIL" ] ;;
		PAGE_SLUG) [ "$value" = "$PAGE_SLUG" ] ;;
		*) return 0 ;; # other keys (CUSTOMER_PASS, for check.js) are not read here
	esac
}

# Read a state file (state.env by default) into the STATE_KEYS variables. Returns 1, saying why,
# when a line is not KEY=VALUE, a key appears twice, a value is not what its key may hold, or a key
# is missing. Every line is checked before any variable is set, so a refused file sets none.
read_state() {
	local file="${1:-$STATE}" line key value seen=" "
	[ -f "$file" ] || return 1
	while IFS= read -r line || [ -n "$line" ]; do
		[ -n "$line" ] || continue
		key="${line%%=*}"
		value="${line#*=}"
		if [ "$key" = "$line" ] || ! [[ "$key" =~ ^[A-Z_]+$ ]]; then
			echo "env.sh: $file: a line is not KEY=VALUE" >&2
			return 1
		fi
		case "$seen" in
			*" $key "*)
				echo "env.sh: $file: $key appears twice" >&2
				return 1
				;;
		esac
		seen="$seen$key "
		if ! state_value_ok "$key" "$value"; then
			echo "env.sh: $file: unexpected value for $key" >&2
			return 1
		fi
	done < "$file"
	for key in $STATE_KEYS $STATE_MARKERS; do
		case "$seen" in
			*" $key "*) ;;
			*)
				echo "env.sh: $file: $key is missing" >&2
				return 1
				;;
		esac
	done
	while IFS= read -r line || [ -n "$line" ]; do
		key="${line%%=*}"
		case " $STATE_KEYS " in
			*" $key "*) printf -v "$key" '%s' "${line#*=}" ;;
		esac
	done < "$file"
}

load_state() {
	[ -f "$STATE" ] || die "no $STATE. Run setup first."
	read_state || die "$STATE is not what setup writes (see above). Run cleanup: if it names this CLI container, it falls back to the markers."
}

# Paths go into sh -c strings in single quotes (csh), so only these characters are let through.
safe_path() {
	[[ "$1" =~ ^/[A-Za-z0-9/._-]+$ ]]
}

debug_log_path() {
	local path
	path="$(wpc eval 'echo ini_get( "error_log" );')"
	[ -z "$path" ] || safe_path "$path" || die "PHP reports a debug.log path with characters this script does not put in a shell command: $path"
	echo "$path"
}

wc_log_dir() {
	local dir
	dir="$(wpc eval 'echo defined( "WC_LOG_DIR" ) ? WC_LOG_DIR : "";')"
	[ -z "$dir" ] || safe_path "$dir" || die "WC_LOG_DIR has characters this script does not put in a shell command: $dir"
	echo "$dir"
}

debug_log_lines() {
	csh "if [ -f '$1' ]; then grep -c '' '$1' || true; else echo 0; fi"
}

# "<bytes> <path>" for every WooCommerce log file.
wc_log_sizes() {
	local dir="$1"
	[ -n "$dir" ] || return 0
	csh "for f in '$dir'*.log; do [ -f \"\$f\" ] && echo \"\$(wc -c < \"\$f\" | tr -d ' ') \$f\"; done; true"
}

install_stub() {
	csh "mkdir -p wp-content/mu-plugins && cp '$STUB_IN_CONTAINER' '$MU_STUB' && php -l '$MU_STUB' >/dev/null"
	echo "stub installed: $MU_STUB (answers PAY.JP for 3 hours, then fails PAY.JP requests)"
}

remove_stub() {
	csh "rm -f '$MU_STUB'"
	if csh "test -e '$MU_STUB'"; then
		die "the stub is still in $MU_STUB. Remove it by hand: the site would fake PAY.JP payments."
	fi
	echo "stub removed"
}

# The fixtures go in through the CLI container; the browser and curl reach the site over HTTP.
# The CLI writes a random token for 60 seconds and the stub sends it back in a header, so another
# site answering on the same URL cannot pass. Needs the stub installed.
# The database's half of the run token: setup wrote it in the option and in state.env. The same
# container name can front another database (wp-env clean, or destroy and start), where state.env's
# IDs name other products and orders, and the stub file (so the site probe) can still be there.
# The site's run token, empty when the option is absent. A wp-cli that fails stops env.sh: it must
# not read as "no run holds the site".
site_run_token() {
	wpc eval "echo (string) get_option( '$RUN_OPTION', '' );"
}

verify_run_token() {
	local token="$1" outcome="$2" site_token
	site_token="$(wpc option get "$RUN_OPTION" 2> /dev/null)" || site_token=""
	[ "$site_token" != "$token" ] || return 0
	# The site's value is not printed: it comes from the database.
	[ -n "$site_token" ] && site_token="another token" || site_token="missing"
	die "$STATE was written for another database: the site's $RUN_OPTION option is $site_token, not the one in $STATE; $outcome"
}

verify_site() {
	local base="$1" token got
	token="$(python3 -c 'import secrets; print(secrets.token_hex(16))')"
	wpc transient set "$PROBE_TRANSIENT" "$token" 60 >/dev/null
	got="$(curl -4 -s --max-time 10 -o /dev/null -D - "$base/" | tr -d '\r' | sed -n 's/^[Xx]-[Cc]ompat-[Cc]heck-[Pp]robe: *//p' | head -n 1 || true)"
	wpc transient delete "$PROBE_TRANSIENT" >/dev/null || true
	if [ -z "$got" ] || [ "$got" != "$token" ]; then
		die "$base/ over IPv4 is not the site the CLI container $CLI changes (the stub's probe header did not come back)."
	fi
	echo "site: $base/ over IPv4 is the site the CLI container changes"
}

preflight() {
	local out home name blockers leftovers
	# Fail closed: without the task's report there is nothing to say the site is safe to change.
	if ! out="$(tasks preflight "$GUEST_EMAIL" "$CUSTOMER_LOGIN" "$CUSTOMER_EMAIL" "$PAGE_SLUG")"; then
		echo "BLOCKER: wp-tasks.php preflight failed (see the error above)"
		return 1
	fi
	echo "$out" | grep -v '^BLOCKER=\|^LEFTOVERS=\|^BLOGNAME=' || true
	home="$(echo "$out" | field HOME)"
	name="$(urldecode "$(echo "$out" | field BLOGNAME)")"
	if [ -z "$home" ] || [ -z "$name" ] || ! echo "$out" | grep -q '^LEFTOVERS='; then
		echo "BLOCKER: wp-tasks.php preflight did not report HOME, BLOGNAME and LEFTOVERS"
		return 1
	fi

	# localhost can resolve to ::1 and reach another process on the same port (docs/testing.md).
	local served
	served="$(curl -4 -s --max-time 10 "$home/wp-json/" | python3 -c 'import json, sys; print(json.load(sys.stdin).get("name", ""))' 2>/dev/null || true)"
	if [ "$served" = "$name" ]; then
		echo "SITE_REACHED=yes ($home over IPv4 serves \"$name\")"
	else
		echo "SITE_REACHED=no ($home over IPv4 serves \"$served\", the CLI sees \"$name\")"
		out="$out"$'\n'"BLOCKER=$home%20does%20not%20serve%20this%20site%20over%20IPv4"
	fi
	if csh "test -e '$MU_STUB'"; then
		out="$out"$'\n'"LEFTOVERS=stub"
	fi

	leftovers="$(echo "$out" | sed -n 's/^LEFTOVERS=//p' | grep -v '^none$' || true)"
	blockers="$(echo "$out" | sed -n 's/^BLOCKER=//p' || true)"
	if [ -n "$leftovers" ]; then
		echo "LEFTOVERS: $(while IFS= read -r line; do urldecode "$line"; done <<< "$leftovers" | awk 'NR > 1 { printf "; " } { printf "%s", $0 }') (run cleanup first)"
	fi
	while IFS= read -r line; do
		[ -n "$line" ] && echo "BLOCKER: $(urldecode "$line")"
	done <<< "$blockers"
	if [ -n "$blockers" ] || [ -n "$leftovers" ]; then
		return 1
	fi
	echo "preflight: ok"
}

setup_failed() {
	rm -f "$STATE_NEW"
	# Two setups can pass preflight together; the one that did not write the run token must not clean
	# up by the markers: they would take the other run's stub and fixtures while it uses them.
	local site_token
	site_token="$(wpc option get "$RUN_OPTION" 2> /dev/null)" || site_token=""
	if [ -n "$site_token" ] && [ "$site_token" != "${SETUP_TOKEN:-}" ]; then
		echo "setup failed; another check holds this site (the $RUN_OPTION option is not this setup's), so nothing is cleaned up" >&2
		rm -f "$BASELINE_LOGS"
		return 0
	fi
	echo "setup failed; cleaning up" >&2
	# A subshell, so a die in cleanup ends only it and setup_exit still releases the lock.
	(cleanup) || true
}

setup_exit() {
	[ "${SETTING_UP:-0}" != 1 ] || setup_failed
	rmdir "$SETUP_LOCK" 2> /dev/null || true
}

setup() {
	# mkdir succeeds for one caller only. A lock left by a killed setup is removed by hand.
	mkdir "$SETUP_LOCK" 2> /dev/null || die "$SETUP_LOCK exists: another setup is running in $RUN_DIR; nothing was changed. If none is (an earlier one was killed), remove that directory and run setup again."
	# EXIT, not ERR: it runs once however setup stops (die, or a failing command in a function).
	trap setup_exit EXIT
	[ ! -f "$STATE" ] || die "$STATE exists: a check is set up already. Run cleanup first."
	preflight || die "preflight failed; nothing was changed."

	local out home log_path log_dir
	home="$(wpc option get home)"
	log_path="$(debug_log_path)"
	log_dir="$(wc_log_dir)"
	# Taken before anything changes, so cleanup removes only the logs this check writes.
	wc_log_sizes "$log_dir" > "$BASELINE_LOGS"

	# Made here, not in wp-tasks.php, so setup_failed knows whether the token in the database is this setup's.
	SETUP_TOKEN="$(python3 -c 'import secrets; print(secrets.token_hex(16))')"
	[[ "$SETUP_TOKEN" =~ ^[0-9a-f]{32}$ ]] || die "could not make a run token."

	# From here on, a failing setup cleans up after itself (setup_exit).
	SETTING_UP=1
	out="$(tasks setup "$GUEST_EMAIL" "$CUSTOMER_LOGIN" "$CUSTOMER_EMAIL" "$PAGE_SLUG" "$SETUP_TOKEN")"

	{
		echo "CLI_CONTAINER=$CLI"
		echo "BASE_URL=$home"
		echo "GUEST_EMAIL=$GUEST_EMAIL"
		echo "CUSTOMER_LOGIN=$CUSTOMER_LOGIN"
		echo "CUSTOMER_EMAIL=$CUSTOMER_EMAIL"
		echo "PAGE_SLUG=$PAGE_SLUG"
		echo "DEBUG_LOG=$log_path"
		echo "DEBUG_LOG_LINES=$(debug_log_lines "$log_path")"
		echo "WC_LOG_DIR=$log_dir"
		echo "STARTED_AT=$(date -u +%Y-%m-%dT%H:%M:%SZ)"
		echo "$out" | grep -E '^[A-Z_]+='
	} > "$STATE_NEW"
	chmod 600 "$STATE_NEW"
	# Checked before it becomes state.env: cleanup refuses a state.env it cannot read.
	read_state "$STATE_NEW" || die "the state setup wrote does not read back (see above)."
	mv "$STATE_NEW" "$STATE"

	install_stub
	verify_site "$BASE_URL"
	trap - EXIT
	SETTING_UP=0
	rmdir "$SETUP_LOCK"
	echo "state: $STATE"
	grep -v '^CUSTOMER_PASS=' "$STATE"
}

check() {
	load_state
	# Before the browser runs: it would place orders with state.env's product and open its admin order.
	verify_run_token "$RUN_TOKEN" "nothing was run. If wp-env was cleaned or recreated since setup, move it out of $RUN_DIR, run cleanup (it then goes by the markers only), and run setup again."
	local sections=("$@")
	[ "${#sections[@]}" -gt 0 ] || sections=(all)
	csh "test -e '$MU_STUB'" || die "the stub is not installed. Run setup (or stub)."
	# The stub fails PAY.JP requests at 180 minutes; do not start a run that would cross it.
	csh "find '$MU_STUB' -mmin -150 | grep -q ." || die "the stub was copied more than 150 minutes ago. Run stub to copy it again."
	verify_site "$BASE_URL"

	local before status=0 errors
	before="$(debug_log_lines "$DEBUG_LOG")"
	[[ "$before" =~ ^[0-9]+$ ]] || die "debug.log line count is not a number: $before"
	COMPAT_RUN_DIR="$RUN_DIR" COMPAT_TASKS="$TASKS_IN_CONTAINER" node "$SCRIPT_DIR/check.js" "${sections[@]}" | python3 "$SCRIPT_DIR/summarize.py" || status=$?

	# WP_DEBUG_DISPLAY is off, so PHP errors show only in debug.log.
	errors="$(csh "sed -n '$((before + 1)),\$p' '$DEBUG_LOG' | grep -vF '$STUB_TAG' | grep -E 'PHP (Fatal error|Parse error|Recoverable fatal error|Warning|Notice|Deprecated)' | cut -c1-400; true")"
	if [ -n "$errors" ]; then
		echo "[NG] PHP errors in debug.log during the check (see which plugin each comes from):"
		echo "$errors"
		status=1
	else
		echo "debug.log: no PHP errors during the check"
	fi
	return "$status"
}

orders() {
	tasks orders "$GUEST_EMAIL"
}

webhook() {
	load_state
	verify_run_token "$RUN_TOKEN" "nothing was run. If wp-env was cleaned or recreated since setup, move it out of $RUN_DIR, run cleanup (it then goes by the markers only), and run setup again."
	csh "test -e '$MU_STUB'" || die "the stub is not installed. Run setup (or stub): it proves the URL is this site."
	verify_site "$BASE_URL"
	local url="$BASE_URL/wp-json/payjp/v2/webhook" code
	code="$(curl -4 -s -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' --data '{}' "$url")"
	echo "no token    -> $code (expect 401)"
	code="$(curl -4 -s -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' -H 'X-Payjp-Webhook-Token: compat-check-wrong-token' --data '{}' "$url")"
	echo "wrong token -> $code (expect 401)"
}

log() {
	load_state
	local from=$((DEBUG_LOG_LINES + 1))
	echo "== debug.log after line $DEBUG_LOG_LINES (stub lines left out)"
	csh "sed -n '$from,\$p' '$DEBUG_LOG' | grep -vF '$STUB_TAG' | cut -c1-400; true"
	echo "== stub calls"
	csh "sed -n '$from,\$p' '$DEBUG_LOG' | grep -oF '$STUB_TAG' >/dev/null && sed -n '$from,\$p' '$DEBUG_LOG' | grep -F '$STUB_TAG' | sed 's/.*\] \[compat-check-stub\] //' | sed -E 's/_compatcheck_[A-Za-z0-9]+/_compatcheck_*/g' | sort | uniq -c; true"
	echo "== WooCommerce logs written since setup (error, critical, alert, emergency, warning entries)"
	local now size path old
	now="$(wc_log_sizes "$WC_LOG_DIR")"
	while read -r size path; do
		[ -n "${path:-}" ] || continue
		# Both come from the container's file listing and go into sh -c and $(( )).
		safe_path "$path" && [[ "$size" =~ ^[0-9]+$ ]] || continue
		old="$(awk -v p="$path" '$2 == p { print $1 }' "$RUN_DIR/wc-logs.before")"
		[ -z "$old" ] || [[ "$old" =~ ^[0-9]+$ ]] || continue
		if [ -z "$old" ]; then
			echo "new: $(basename "$path")"
			old=0
		elif [ "$old" = "$size" ]; then
			continue
		else
			echo "grew: $(basename "$path")"
		fi
		csh "tail -c +$((old + 1)) '$path' | grep -iE ' (error|critical|alert|emergency|warning) ' | cut -c1-300; true"
	done <<< "$now"
}

cleanup() {
	local force_markers=0
	case "${1:-}" in
		"") ;;
		--markers-only) force_markers=1 ;;
		*) die "cleanup takes no argument but --markers-only." ;;
	esac
	# A setup running in this directory owns what is in it; setup_failed calls cleanup while it holds the lock.
	[ "${SETTING_UP:-0}" = 1 ] || [ ! -d "$SETUP_LOCK" ] || die "$SETUP_LOCK exists: a setup is running in $RUN_DIR; nothing was changed. If none is (it was killed), remove that directory and run cleanup again."
	local markers_hint="move it out of $RUN_DIR and run cleanup again: it then goes by the markers only (and stops if the site holds a run token, unless you add --markers-only)."

	local verified_token=""
	# Before anything changes: state.env names the CLI container setup used, and another container
	# is another wp-env, so nothing is touched there. The line is read as data, like the rest.
	if [ -f "$STATE" ]; then
		local recorded
		recorded="$(sed -n 's/^CLI_CONTAINER=//p' "$STATE" | head -n 1)"
		if [ "$recorded" != "$CLI" ]; then
			die "$STATE was written for the CLI container ${recorded:-(none)}, not $CLI; nothing was changed. If it belongs to this site after all, $markers_hint"
		fi
		# A state.env without a usable token line does not read either, and goes by the markers below.
		local token
		token="$(sed -n 's/^RUN_TOKEN=//p' "$STATE" | head -n 1)"
		if [[ "$token" =~ ^[0-9a-f]{32}$ ]]; then
			verify_run_token "$token" "nothing was changed. If wp-env was cleaned or recreated since setup, $markers_hint"
			# The site's token is this state.env's: an unreadable line further down does not make it another run's.
			verified_token="$token"
		fi
	fi

	local have_state=0
	if [ -f "$STATE" ] && read_state; then
		have_state=1
	else
		# The markers are the same for every run on this site, so by the markers alone this cleanup
		# would take another check's stub and fixtures, and its run token. It goes ahead only when no
		# run holds the site, the token is the failing setup's own or this state.env's, or the user said so.
		local site_token
		site_token="$(site_run_token)" || die "could not read the $RUN_OPTION option; nothing was changed."
		if [ -n "$site_token" ] && [ "$site_token" != "${SETUP_TOKEN:-}" ] && [ "$site_token" != "$verified_token" ] && [ "$force_markers" = 0 ]; then
			die "no usable $STATE, and the site holds a run token ($RUN_OPTION) that this cleanup cannot match: another check may be using the site, and the markers would take its stub and fixtures. Nothing was changed. If no other check is running (its state.env was lost), run: env.sh cleanup --markers-only"
		fi
	fi

	# The stub goes first: left behind, it makes the site fake PAY.JP payments.
	remove_stub

	local product_id="" total_sales="" stock="" stock_status="" admin_order="" edit_lock="" sessions_max="" mails_max="" lookup_max=""
	if [ "$have_state" = 1 ]; then
		# shellcheck disable=SC2153 # read_state sets the STATE_KEYS variables (printf -v)
		product_id="$PRODUCT_ID"
		total_sales="$PRODUCT_TOTAL_SALES"
		stock="$PRODUCT_STOCK"
		stock_status="$PRODUCT_STOCK_STATUS"
		admin_order="$ADMIN_ORDER_ID"
		edit_lock="$ADMIN_ORDER_EDIT_LOCK"
		sessions_max="$SESSIONS_MAX_ID"
		mails_max="$MAILS_MAX_ID"
		lookup_max="$LOOKUP_MAX_ID"
	else
		echo "no usable $STATE: cleaning up by markers only; the product counters and the admin order's edit lock are not restored, and the session, mail log and customer lookup rows are left alone"
	fi
	tasks cleanup "$GUEST_EMAIL" "$CUSTOMER_LOGIN" "$CUSTOMER_EMAIL" "$PAGE_SLUG" "$product_id" "$total_sales" "$stock" "$stock_status" "$admin_order" "$edit_lock" "$sessions_max" "$mails_max" "$lookup_max"

	local log_path="${DEBUG_LOG:-}" log_dir="${WC_LOG_DIR:-}"
	[ -n "$log_path" ] || log_path="$(debug_log_path)" || log_path=""
	[ -n "$log_dir" ] || log_dir="$(wc_log_dir)" || log_dir=""
	if [ -n "$log_path" ] && csh "test -f '$log_path'"; then
		csh "grep -cF '$STUB_TAG' '$log_path' | sed 's/^/debug.log stub lines removed: /'; sed -i '/\\] \\[compat-check-stub\\] /d' '$log_path'; true"
		echo "debug.log lines: $(csh "grep -c '' '$log_path' || true") (before the check: ${DEBUG_LOG_LINES:-unknown})"
	fi

	# Only the place-order-debug logs this check created; the user's own logs stay. The baseline
	# counts only while it belongs to this check: setup wrote it and cleanup has not run since.
	if [ -f "$BASELINE_LOGS" ] && { [ -f "$STATE" ] || [ "${SETTING_UP:-0}" = 1 ]; } && [ -n "$log_dir" ]; then
		local size path removed=0
		while read -r size path; do
			[ -n "${path:-}" ] || continue
			safe_path "$path" || continue
			case "$(basename "$path")" in
				place-order-debug-*) ;;
				*) continue ;;
			esac
			if ! awk -v p="$path" '$2 == p { found = 1 } END { exit !found }' "$BASELINE_LOGS"; then
				csh "rm -f '$path'"
				removed=$((removed + 1))
			fi
		done <<< "$(wc_log_sizes "$log_dir")"
		echo "place-order-debug logs removed: $removed"
	elif [ -f "$BASELINE_LOGS" ]; then
		echo "place-order-debug logs: left alone ($BASELINE_LOGS is from an earlier check)"
	fi
	[ ! -f "$BASELINE_LOGS" ] || mv "$BASELINE_LOGS" "$RUN_DIR/wc-logs.cleaned"

	if [ -f "$STATE" ]; then
		mv "$STATE" "$RUN_DIR/state.cleaned.env"
		sed -i.bak '/^CUSTOMER_PASS=/d' "$RUN_DIR/state.cleaned.env" && rm -f "$RUN_DIR/state.cleaned.env.bak"
	fi

	local left
	left="$(tasks preflight "$GUEST_EMAIL" "$CUSTOMER_LOGIN" "$CUSTOMER_EMAIL" "$PAGE_SLUG" | sed -n 's/^LEFTOVERS=//p')"
	if csh "test -e '$MU_STUB'"; then
		left="stub"
	fi
	if [ "$left" = "none" ]; then
		echo "after cleanup: nothing left"
	else
		echo "after cleanup: LEFT $(urldecode "${left:-unknown}")" >&2
		return 1
	fi
}

command="${1:-}"
[ $# -eq 0 ] || shift
case "$command" in
	preflight) preflight ;;
	setup) setup ;;
	stub) install_stub ;;
	check) check "$@" ;;
	orders) orders ;;
	webhook) webhook ;;
	log) log ;;
	cleanup) cleanup "$@" ;;
	*)
		sed -n '2,/^set -euo pipefail$/p' "$0" | sed '$d' | sed 's/^# \{0,1\}//'
		exit 2
		;;
esac
