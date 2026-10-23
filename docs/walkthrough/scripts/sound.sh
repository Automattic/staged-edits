#!/usr/bin/env bash
# Generates the music bed and sound effects in narration/sound.json with
# ElevenLabs, cached by prompt in assets/audio/sound/. Reads ELEVENLABS_API_KEY
# from the environment only; the key goes to curl as a 0600 header file in a
# private temp dir, never on a command line, and is removed on exit.
set -euo pipefail
cd "$(dirname "$0")/.."
CFG=narration/sound.json
OUT=assets/audio/sound
mkdir -p "$OUT"
[ -n "${ELEVENLABS_API_KEY:-}" ] || { echo "sound.sh: ELEVENLABS_API_KEY is not set" >&2; exit 1; }

HDR_DIR="$(mktemp -d "${TMPDIR:-/tmp}/sound-el.XXXXXX")"
HDR="$HDR_DIR/xi-api-key.hdr"
trap 'rm -f "$HDR"; rmdir "$HDR_DIR" 2>/dev/null || true' EXIT
( umask 077; printf 'xi-api-key: %s\n' "$ELEVENLABS_API_KEY" > "$HDR" )

credits() { curl -sS -m 30 -H @"$HDR" https://api.elevenlabs.io/v1/user/subscription | jq -r '"\(.character_count)/\(.character_limit)"'; }
echo "sound.sh: credits used before: $(credits)"

# fetch <name> <cache-key> <url> <json-body>
fetch() {
  local name="$1" key="$2" url="$3" body="$4" mp3="$OUT/$1.mp3" stamp="$OUT/$1.key"
  if [ -f "$mp3" ] && [ "$(cat "$stamp" 2>/dev/null)" = "$key" ]; then
    echo "  = $name (cached)"; return
  fi
  local code
  code=$(printf '%s' "$body" | curl -sS -m 300 -o "$mp3.part" -w '%{http_code}' -X POST "$url" \
    -H @"$HDR" -H "Content-Type: application/json" --data-binary @-)
  if [ "$code" != 200 ]; then
    echo "sound.sh: $name: HTTP $code" >&2; head -c 400 "$mp3.part" >&2; echo >&2; rm -f "$mp3.part"; exit 1
  fi
  mv "$mp3.part" "$mp3"; printf '%s' "$key" > "$stamp"
  echo "  + $name ($(ffprobe -v error -show_entries format=duration -of csv=p=0 "$mp3")s)"
}

M_PROMPT="$(jq -r .music.prompt "$CFG")"; M_LEN="$(jq -r .music.lengthSeconds "$CFG")"
fetch "$(jq -r .music.id "$CFG")" "music|$M_LEN|$M_PROMPT" "https://api.elevenlabs.io/v1/music?output_format=mp3_44100_192" \
  "$(jq -n --arg p "$M_PROMPT" --argjson ms "$(( M_LEN * 1000 ))" '{prompt: $p, music_length_ms: $ms, model_id: "music_v1"}')"

for name in $(jq -r '.effects | keys[]' "$CFG"); do
  P="$(jq -r --arg n "$name" '.effects[$n].prompt' "$CFG")"; SEC="$(jq -r --arg n "$name" '.effects[$n].seconds' "$CFG")"
  fetch "$name" "sfx|$SEC|$P" "https://api.elevenlabs.io/v1/sound-generation?output_format=mp3_44100_192" \
    "$(jq -n --arg t "$P" --argjson s "$SEC" '{text: $t, duration_seconds: $s, prompt_influence: 0.6}')"
done

echo "sound.sh: credits used after: $(credits)"
