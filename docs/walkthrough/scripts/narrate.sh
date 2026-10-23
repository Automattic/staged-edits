#!/usr/bin/env bash
# Synthesises narration/lines.json with the demo-video skill's own engine.
#
#   scripts/narrate.sh            # the voice in lines.json (ElevenLabs Alice)
#   DEMO_TTS=say scripts/narrate.sh   # offline scratch track, same timings pipeline
#
# The skill caches per line on engine + voice + text, so re-running after a
# script edit only pays for the lines that changed. Writes
# assets/audio/narration/{audio/<id>.aiff, durations.json}; scripts/build.mjs
# takes it from there.
set -euo pipefail
cd "$(dirname "$0")/.."
LINES=narration/lines.json
OUT=assets/audio/narration
SKILL="${DEMO_VIDEO_SKILL:-$HOME/.claude/skills/demo-video}"

SPEC="$(mktemp "${TMPDIR:-/tmp}/walkthrough-spec.XXXXXX")"
trap 'rm -f "$SPEC"' EXIT
jq --arg out "$PWD/$OUT" '{outDir: $out, scenes: [.lines[] | {id, narration: .text}]}' "$LINES" > "$SPEC"

export DEMO_TTS="${DEMO_TTS:-$(jq -r .voice.engine "$LINES")}"
export DEMO_EL_VOICE="${DEMO_EL_VOICE:-$(jq -r .voice.voiceId "$LINES")}"
export DEMO_EL_MODEL="${DEMO_EL_MODEL:-$(jq -r .voice.model "$LINES")}"
export DEMO_VOICE="${DEMO_VOICE:-Daniel (Enhanced)}"   # only read when DEMO_TTS=say

"$SKILL/scripts/narrate.sh" "$SPEC"
