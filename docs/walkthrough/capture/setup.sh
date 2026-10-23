#!/usr/bin/env bash
# Stages both wp-env sites for the walkthrough captures.
#
#   8891 (tests site)  stock WordPress: Staged Edits is inactive there. Act 1.
#   8890 (dev site)    Staged Edits active. Acts 3+.
#
# Both get the same fictional newsroom post, so Act 1 and Act 3 tell one story.
# Run from anywhere with this project's wp-env up on 8890/8891. Writes
# capture/state.json (post IDs and the originals teardown.sh restores).
set -euo pipefail
cd "$(dirname "$0")/../../.."
export WP_ENV_PORT=8890 WP_ENV_TESTS_PORT=8891
STATE=docs/walkthrough/capture/state.json

dev()   { npx wp-env run cli       wp "$@" 2>/dev/null | grep -v -E '^(ℹ|✔)' ; }
stock() { npx wp-env run tests-cli wp "$@" 2>/dev/null | grep -v -E '^(ℹ|✔)' ; }

SITE_NAME="Northgate Daily"
TITLE="Main Street bridge reopens Monday"
P1="The Main Street bridge reopens to traffic on Monday morning after eight months of repairs, the city’s public works department said Thursday."
P2="Both lanes and the pedestrian walkway will be open. Buses on routes 4 and 12 return to their usual stops the same day."
EXCERPT="Both lanes and the walkway open Monday after eight months of repairs."
# The block editor's own serialization, so untouched blocks diff as unchanged.
CONTENT="$(printf '<!-- wp:paragraph -->\n<p>%s</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>%s</p>\n<!-- /wp:paragraph -->' "$P1" "$P2")"

# Editor chrome for a clean capture: no welcome guide, settings sidebar open on
# the post tab, Summary panel expanded.
PREFS="$(python3 - <<'PY'
import json, datetime
p = {"welcomeGuide": False, "isComplementaryAreaVisible": True,
     "complementaryArea": "edit-post/document", "openPanels": ["post-status"],
     "fullscreenMode": True, "showListViewByDefault": False}
print(json.dumps({"core": p, "core/edit-post": p,
                  "_modified": datetime.datetime.now(datetime.UTC).strftime("%Y-%m-%dT%H:%M:%S.000Z")}))
PY
)"

if [ ! -f "$STATE" ]; then
  ORIG_DEV_NAME="$(dev option get blogname)"
  ORIG_STOCK_NAME="$(stock option get blogname)"
  ORIG_STOCK_TEMPLATE="$(stock option get template)"
  ORIG_STOCK_STYLESHEET="$(stock option get stylesheet)"
else
  ORIG_DEV_NAME="$(jq -r .orig.devName "$STATE")"
  ORIG_STOCK_NAME="$(jq -r .orig.stockName "$STATE")"
  ORIG_STOCK_TEMPLATE="$(jq -r .orig.stockTemplate "$STATE")"
  ORIG_STOCK_STYLESHEET="$(jq -r .orig.stockStylesheet "$STATE")"
fi

[ "$(stock plugin get save-without-publish --field=status)" = inactive ] \
  || { echo "setup.sh: Staged Edits is active on 8891; Act 1 must be stock WordPress" >&2; exit 1; }

stock theme activate twentytwentyfive >/dev/null
for site in dev stock; do
  $site option update blogname "$SITE_NAME" >/dev/null
  $site option update blogdescription "" >/dev/null
  $site user meta update admin wp_persisted_preferences --format=json "$PREFS" >/dev/null
done

colleague() {
  # Act 3's colleague: a demo-only editor on the dev site, so their screen reads
  # as a different person. Created here, deleted by teardown.sh.
  if ! dev user get jordan --field=ID >/dev/null 2>&1; then
    COLLEAGUE_PASS="$(openssl rand -hex 12)"
    dev user create jordan jordan@example.com --role=editor --display_name="Jordan Lee" \
      --first_name=Jordan --last_name=Lee --user_pass="$COLLEAGUE_PASS" >/dev/null
    dev user meta update jordan wp_persisted_preferences --format=json "$PREFS" >/dev/null
  else
    COLLEAGUE_PASS="$(jq -r '.colleague.pass // empty' "$STATE" 2>/dev/null || true)"
  fi
  dev term get category transportation --by=slug --field=term_id >/dev/null 2>&1 \
    || dev term create category Transportation --slug=transportation >/dev/null
}
colleague

mk() {
  $1 post create --post_type=post --post_status=publish --post_author=1 \
    --post_title="$TITLE" --post_excerpt="$EXCERPT" --post_content="$CONTENT" \
    --post_date="$(date -v-2H '+%Y-%m-%d %H:%M:%S')" --porcelain
}
STOCK_ID="$(mk stock)"
DEV_ID="$(mk dev)"

jq -n --arg dn "$ORIG_DEV_NAME" --arg sn "$ORIG_STOCK_NAME" \
      --arg st "$ORIG_STOCK_TEMPLATE" --arg ss "$ORIG_STOCK_STYLESHEET" \
      --argjson stock "$STOCK_ID" --argjson dev "$DEV_ID" \
      --arg p1 "$P1" --arg p2 "$P2" --arg title "$TITLE" --arg cpass "$COLLEAGUE_PASS" \
  '{stock: {base: "http://localhost:8891", postId: $stock},
    dev:   {base: "http://localhost:8890", postId: $dev},
    post:  {title: $title, p1: $p1, p2: $p2},
    colleague: {user: "jordan", pass: $cpass},
    orig:  {devName: $dn, stockName: $sn, stockTemplate: $st, stockStylesheet: $ss}}' > "$STATE"
cat "$STATE"
