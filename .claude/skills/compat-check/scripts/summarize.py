"""Summarize the JSON lines check.js prints (stdin) for the compat-check skill.

For each step: the HTTP status, the expectations that failed (NG), PHP errors in
the page, and console or HTTP errors. Events known to come from WordPress,
WooCommerce or the stub are counted per kind instead of listed, so a new event
stands out. Exits 1 when an expectation failed, a step aborted, a page showed a
PHP error, a payjp-for-wc script threw or logged an error, or a payjp-for-wc
REST route answered 5xx. (PHP errors that only reach debug.log are env.sh
check's to report.)
"""

import json
import re
import sys

# (name, pattern on the event text) for events that do not come from payjp-for-wc.
KNOWN = [
    ("payments.js rejects the stub's fake client_secret", re.compile(r"引数が不正です|Widgets session not loaded|invalid.*client_secret", re.I)),
    # Only the selectors WooCommerce owns: a useSelect warning from the plugin's block names other keys.
    ("WooCommerce useSelect warning", re.compile(r"useSelect[\s\S]*Non-equal value keys:[\s\S]*\b(getValidationError|alerts|previewSiteBtnTrackData)\b")),
    ("WooCommerce admin uses privateApis.Menu (deprecated in WP 7.2)", re.compile(r"privateApis\.Menu")),
    ("wc.wcBlocksData dependency warning (WooCommerce Subscriptions build)", re.compile(r"wc\.wcBlocksData|wc-blocks-data-store")),
    ("WooCommerce placeholder image", re.compile(r"woocommerce-placeholder")),
    ("WooCommerce admin List component (items prop deprecated)", re.compile(r"List with items prop is deprecated")),
    ("jQuery Migrate: jQuery.fn.sort() (payjp-for-wc has no .sort())", re.compile(r"JQMIGRATE: jQuery\.fn\.sort\(\)")),
]


def known_kind(event):
    # An event from the payjp-for-wc files is always listed.
    if event.get("origin") == "plugin":
        return None
    # A failed resource load names the resource in the url, not in the text.
    subject = event.get("text", "") + " " + event.get("url", "")
    for name, pattern in KNOWN:
        if pattern.search(subject):
            return name
    return None


PLUGIN_REST = re.compile(r"/wp-json/payjp/|[?&]rest_route=/payjp/")


def plugin_failure(event):
    """An event that makes the step NG: payjp-for-wc broke, not just warned."""
    if event.get("origin") == "plugin" and event["kind"] in ("pageerror", "console.error"):
        return True
    return event["kind"].startswith("http5") and bool(PLUGIN_REST.search(event.get("text", "")))


def main():
    steps = 0
    problems = 0
    known_counts = {}
    for raw in sys.stdin:
        line = raw.strip()
        if not line.startswith("{"):
            if line:
                print(line)
            continue
        entry = json.loads(line)
        steps += 1
        result = entry.get("result") or {}
        signals = entry.get("signals") or {}
        expect = result.pop("expect", {}) or {}
        failed = sorted(name for name, ok in expect.items() if not ok)
        broke = [e for e in entry.get("events", []) if plugin_failure(e)]
        mark = "NG" if failed or broke or result.get("error") or signals.get("fatal") or signals.get("phpNotice") else "ok"
        if mark == "NG":
            problems += 1
        print(f"[{mark}] {entry['label']}  {entry.get('status')}  {entry.get('url', '')}")
        if failed:
            print("     expectation failed: " + ", ".join(failed))
        if broke:
            print(f"     payjp-for-wc errors: {len(broke)} (listed below)")
        if result.get("error"):
            print("     error: " + result["error"])
        if signals.get("fatal") or signals.get("phpNotice"):
            print(f"     PHP: fatal={signals.get('fatal')} notice={signals.get('phpNotice')}")
        details = {k: v for k, v in result.items() if k != "error"}
        if details:
            print("     " + json.dumps(details, ensure_ascii=False)[:400])
        seen = set()
        for event in entry.get("events", []):
            kind = known_kind(event)
            if kind:
                known_counts[kind] = known_counts.get(kind, 0) + 1
                continue
            key = (event["kind"], event.get("origin"), event["text"][:100])
            if key in seen:
                continue
            seen.add(key)
            flag = "!!" if event.get("origin") == "plugin" else "  "
            print(f"   {flag} {event['kind']} [{event.get('origin')}] {event['text'][:240]}")
    if known_counts:
        print("known events (not from payjp-for-wc):")
        for kind, count in sorted(known_counts.items()):
            print(f"     {count:3d}  {kind}")
    print(f"steps: {steps}, NG: {problems}  (!! = event from the payjp-for-wc files)")
    return 1 if problems else 0


if __name__ == "__main__":
    sys.exit(main())
