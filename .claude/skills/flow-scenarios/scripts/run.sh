#!/usr/bin/env bash
# Run a scenario file on the wp-env development site, with PAY.JP answered by a stub, in both
# order storages, and compare the results.
#
#   run.sh <scenario.php> --out <dir> [--base <git ref>]
#   run.sh cleanup
#
# Without --base the code of the work tree runs, uncommitted changes included. With --base the
# same scenarios also run with includes/ and languages/ of that ref. The work tree is never changed.
#
# Files in <dir>: after-hpos.txt, after-posts.txt, and with --base before-hpos.txt, before-posts.txt.
#
# Exit status: 0 every run is valid (differences are for the reader to judge), 1 a run is not
# valid, 2 wrong usage or no site to run on.
set -euo pipefail

SCRIPTS="$(cd "$(dirname "$0")" && pwd -P)"
REPO_ROOT="$(cd "$SCRIPTS/../../../.." && pwd -P)"
PLUGIN_IN_CONTAINER=/var/www/html/wp-content/plugins/payjp-for-wc
SCRIPTS_IN_CONTAINER="$PLUGIN_IN_CONTAINER/.claude/skills/flow-scenarios/scripts"
# WP Mail Logging would store every mail, although none is sent. The others only add noise.
SKIP_PLUGINS=wp-mail-logging,query-monitor,debug-bar,wp-crontrol,plugin-check

die() {
	echo "run.sh: $*" >&2
	exit 2
}

usage() {
	sed -n '2,15p' "$0" | sed 's/^# \{0,1\}//' >&2
	exit 2
}

# The CLI container of the wp-env development site that mounts this repository.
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

# start <task> <storage> <plugin dir in the container, or empty> <output file>
start() {
	docker exec -e FS_TASK="$1" -e FS_STORAGE="$2" -e FS_PLUGIN_DIR="$3" -e FS_RUN="$RUN$RANDOM" -e FS_SCENARIO="$TMP_IN_CONTAINER/scenario.php" \
		"$CLI" wp --skip-plugins="$SKIP_PLUGINS" --require="$SCRIPTS_IN_CONTAINER/boot.php" \
		eval-file "$SCRIPTS_IN_CONTAINER/run-scenario.php" >"$4" 2>&1
}

# A run that stopped early has no RESULT line. PHP messages from before the scenarios start carry paths and
# line numbers, so the output cannot be compared. Those of a scenario are in the output as "log: PHP message",
# without them: the run stays valid, so that a change that fixes one can be compared, and they are listed here.
check() {
	local messages
	if [ "$(tail -n 1 "$1")" != "RESULT ok" ]; then
		echo "NOT VALID  $1"
		grep -E 'FAILED|RESULT failed|Fatal error|Error:' "$1" | head -n 20 | sed 's/^/    /' || true
		[ -s "$1" ] && tail -n 3 "$1" | sed 's/^/    | /'
		return 1
	fi
	if grep -qE '^(PHP )?(Warning|Notice|Deprecated): ' "$1"; then
		echo "NOT VALID  $1 (PHP messages)"
		grep -E '^(PHP )?(Warning|Notice|Deprecated): ' "$1" | sort | uniq -c | head -n 10
		return 1
	fi
	echo "valid      $1 ($(grep -c '^## ' "$1") scenarios)"
	messages="$(grep -oE 'PHP message in .*' "$1" | sort | uniq -c || true)"
	if [ -n "$messages" ]; then
		echo "           PHP messages in the scenarios (see the \"log:\" lines):"
		head -n 10 <<<"$messages"
	fi
}

# compare <title> <old> <new>
compare() {
	echo
	if diff -q "$2" "$3" >/dev/null; then
		echo "== $1: the same"
	else
		echo "== $1: different"
		diff -U 1 -F '^## ' "$2" "$3" || true
	fi
}

[ $# -ge 1 ] || usage
RUN="$(date +%s)$$"
TMP_IN_CONTAINER="/tmp/flow-scenarios-$RUN"

if [ "$1" = cleanup ]; then
	[ $# -eq 1 ] || usage
	CLI="$(find_cli)"
	status=0
	for storage in hpos posts; do
		out="$(mktemp)"
		start cleanup "$storage" "" "$out" || true
		echo "$storage: $(tail -n 2 "$out" | tr '\n' ' ')"
		[ "$(tail -n 1 "$out")" = "RESULT ok" ] || status=1
		rm -- "$out"
	done
	exit "$status"
fi

SCENARIO="$1"
shift
OUT=""
BASE=""
while [ $# -gt 0 ]; do
	case "$1" in
		--out | --base)
			[ $# -ge 2 ] && [ -n "$2" ] || usage
			if [ "$1" = --out ]; then OUT="$2"; else BASE="$2"; fi
			shift 2
			;;
		*) usage ;;
	esac
done
[ -f "$SCENARIO" ] || die "no such file: $SCENARIO"
[ -n "$OUT" ] || die "--out is required: a directory outside the repository."
mkdir -p -- "$OUT"
OUT="$(cd "$OUT" && pwd -P)"
case "$OUT/" in
	"$REPO_ROOT"/*) die "--out must be outside the repository: the site serves the plugin directory." ;;
esac
if [ -n "$BASE" ]; then
	BASE_SHA="$(git -C "$REPO_ROOT" rev-parse --verify --quiet "$BASE^{commit}")" || die "no such commit: $BASE"
fi
CLI="$(find_cli)"

trap 'docker exec "$CLI" rm -r -- "$TMP_IN_CONTAINER" || true' EXIT
docker exec "$CLI" mkdir -p "$TMP_IN_CONTAINER/base"
docker exec -i "$CLI" sh -c "cat > $TMP_IN_CONTAINER/scenario.php" <"$SCENARIO"

echo "after:  work tree at $(git -C "$REPO_ROOT" rev-parse --short HEAD)$([ -z "$(git -C "$REPO_ROOT" status --porcelain -- includes languages payjp-for-wc.php)" ] || echo ' with uncommitted changes')"
if [ -n "$BASE" ]; then
	echo "before: $(git -C "$REPO_ROOT" log -1 --format='%h %s' "$BASE_SHA")"
	git -C "$REPO_ROOT" archive "$BASE_SHA" includes languages | docker exec -i "$CLI" tar -x -C "$TMP_IN_CONTAINER/base"
	git -C "$REPO_ROOT" diff --quiet "$BASE_SHA" -- payjp-for-wc.php ||
		echo "note:   payjp-for-wc.php differs, and both runs use the one of the work tree."
fi
echo

# One after the other: at the same time they make the database deadlock.
files=(after-hpos after-posts)
[ -z "$BASE" ] || files+=(before-hpos before-posts)
for name in "${files[@]}"; do
	dir=""
	case "$name" in before-*) dir="$TMP_IN_CONTAINER/base" ;; esac
	start run "${name#*-}" "$dir" "$OUT/$name.txt" || true
done

status=0
for name in "${files[@]}"; do
	check "$OUT/$name.txt" || status=1
done
[ "$status" -eq 0 ] || exit 1

compare "HPOS and posts storage (after)" "$OUT/after-hpos.txt" "$OUT/after-posts.txt"
if [ -n "$BASE" ]; then
	compare "before and after (HPOS)" "$OUT/before-hpos.txt" "$OUT/after-hpos.txt"
	# Shown only when it says something else than the HPOS one.
	if ! diff -q <(diff "$OUT/before-hpos.txt" "$OUT/after-hpos.txt") <(diff "$OUT/before-posts.txt" "$OUT/after-posts.txt") >/dev/null; then
		compare "before and after (posts storage)" "$OUT/before-posts.txt" "$OUT/after-posts.txt"
	else
		echo "== before and after (posts storage): as with HPOS"
	fi
fi
