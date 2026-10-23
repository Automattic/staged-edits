#!/usr/bin/env bash
# Undoes setup.sh: deletes the walkthrough posts (and any staged copy of the
# dev one) and puts back the site names and the 8891 theme it found.
set -euo pipefail
cd "$(dirname "$0")/../../.."
export WP_ENV_PORT=8890 WP_ENV_TESTS_PORT=8891
STATE=docs/walkthrough/capture/state.json
[ -f "$STATE" ] || { echo "teardown.sh: no $STATE, nothing to undo"; exit 0; }

dev()   { npx wp-env run cli       wp "$@" 2>/dev/null | grep -v -E '^(ℹ|✔)' ; }
stock() { npx wp-env run tests-cli wp "$@" 2>/dev/null | grep -v -E '^(ℹ|✔)' ; }

DEV_ID="$(jq -r .dev.postId "$STATE")"
STOCK_ID="$(jq -r .stock.postId "$STATE")"
COPY_ID="$(dev post meta get "$DEV_ID" _staged_edits_staged_copy_id || true)"
# Trash is the plugin's discard path from code; a forced delete of a copy is refused.
[ -n "$COPY_ID" ] && dev post delete "$COPY_ID" >/dev/null || true
dev staged-edits repair "$DEV_ID" >/dev/null || true
dev post delete "$DEV_ID" --force >/dev/null || true
stock post delete "$STOCK_ID" --force >/dev/null || true

dev user delete jordan --reassign=1 --yes >/dev/null 2>&1 || true
TERM_ID="$(dev term get category transportation --by=slug --field=term_id 2>/dev/null || true)"
[ -n "$TERM_ID" ] && dev term delete category "$TERM_ID" >/dev/null || true
dev option update blogname "$(jq -r .orig.devName "$STATE")" >/dev/null
stock option update blogname "$(jq -r .orig.stockName "$STATE")" >/dev/null
stock option update template "$(jq -r .orig.stockTemplate "$STATE")" >/dev/null
stock option update stylesheet "$(jq -r .orig.stockStylesheet "$STATE")" >/dev/null
rm -f "$STATE"
echo "teardown.sh: restored"
