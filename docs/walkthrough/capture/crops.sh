#!/usr/bin/env bash
# Cuts the primary-button crops the Act 1/2 scenes use, straight from the
# captures (2x pixels; boxes from captures/a1.json and a2.json, CSS px).
set -euo pipefail
cd "$(dirname "$0")/../captures"
mkdir -p crops
PAD=10

crop() { # crop <src.png> <box-json> <out.png>
  read -r x y w h < <(jq -r "$2 | \"\(.x) \(.y) \(.w) \(.h)\"" "$4")
  ffmpeg -hide_banner -loglevel error -y -i "$1" \
    -vf "crop=$(( (w + 2*PAD) * 2 )):$(( (h + 2*PAD) * 2 )):$(( (x - PAD) * 2 )):$(( (y - PAD) * 2 ))" "$3"
}

TYPED=$(printf '%04d' "$(jq .frames.typingEnd a1.json)")
crop "a1-edit/$TYPED.png" .boxes.editor.save crops/save-stock.png a1.json
crop a2-editor-dirty.png .dirty.box crops/stage-changes.png a2.json
file crops/*.png
