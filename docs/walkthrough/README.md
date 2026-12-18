# Staged Edits walkthrough video

A HyperFrames project: HTML compositions rendered to MP4. The script is in [SCRIPT.md](SCRIPT.md),
the brand tokens in [frame.md](frame.md). The finished film is
[media/staged-edits-walkthrough.mp4](media/staged-edits-walkthrough.mp4), which the plugin's README
links to.

## What is in git

Only what rebuilds the film: the capture scripts, the shot lists (`scenes/`), the narration and
sound data (`narration/`), the hand-written scenes, the generators in `scripts/`, and the web copy
of the film in `media/`. Everything else is regenerated or fetched, and ignored by
[.gitignore](.gitignore): the brand fonts and logo (licensed), captures, narration and music,
renders, HyperFrames' cache, and the generated `index.html`, `timing.js` and scenes.

## Rebuild from scratch

Needs this repo's wp-env on 8890/8891, with its second site switched on. The repository's
`.wp-env.json` starts one site, and Act 1 is filmed on a second, stock WordPress, so add this to
a local `.wp-env.override.json` (which is not committed) before starting:

```json
{ "testsEnvironment": true }
```

Then `WP_ENV_PORT=8890 WP_ENV_TESTS_PORT=8891 npx wp-env start` brings up both, and
`capture/setup.sh` stages them. Also needs node, ffmpeg, whisper-cli with a medium model (`WHISPER_MODEL=/path/to/ggml-medium.bin`), and
`ELEVENLABS_API_KEY` in the environment for narration and sound. `scripts/narrate.sh` drives a
demo-video skill's TTS engine (`DEMO_VIDEO_SKILL`); any engine that writes the same
`durations.json` and per-line audio will do.

```bash
# 1. Brand assets (not in git: Aktiv Grotesk is a commercial font, the logo a trademark).
#    Needs github.a8c.com access.
git clone --depth 1 --filter=blob:none --sparse git@github.a8c.com:Automattic/brand-os-data.git /tmp/bod
git -C /tmp/bod sparse-checkout set --no-cone /brands/wordpress-vip/fonts/ /dist/brand-ai-kits/wordpress-vip/assets/logo/
mkdir -p assets/fonts assets/brand
cp /tmp/bod/brands/wordpress-vip/fonts/Aktiv-Grotesk/*.ttf assets/fonts/
cp /tmp/bod/dist/brand-ai-kits/wordpress-vip/assets/logo/*.svg assets/brand/

# 2. Real UI captures from wp-env (Act 1 on 8891, stock WordPress; the rest on 8890).
capture/setup.sh
node capture/act1.mjs && node capture/act2.mjs && capture/crops.sh
node capture/act3.mjs         # Act 2's payoff and Act 3, one continuous real session

#    The reader's view is the brand team's "Northgate Daily" live-site mockup, rebuilt as
#    capture/mockup.html and rendered in each text state the film shows. Needs Lora and Inter
#    (OFL, from Google Fonts) in assets/fonts; no wp-env.
node capture/mockup.mjs

# 3. Scenes from shot lists, narration, sound, then timing.
node scripts/scenes.mjs       # scenes/*.json -> compositions/ (after any recapture)
node scripts/cli-scene.mjs    # the WP-CLI scene, from the captured output
scripts/narrate.sh            # ElevenLabs narration, cached per line
scripts/sound.sh              # ElevenLabs music bed and effects; cached by prompt
node scripts/build.mjs        # word timings (whisper.cpp), timing.js, index.html

# 4. Check, look, render (local only).
npx hyperframes check
npx hyperframes render -o renders/walkthrough.mp4

# 5. The web copy the README links to.
ffmpeg -i renders/walkthrough.mp4 -c:v libx264 -preset slow -crf 27 -pix_fmt yuv420p \
  -tune stillimage -c:a aac -b:a 128k -movflags +faststart media/staged-edits-walkthrough.mp4

capture/teardown.sh           # remove the demo posts, restore site names and theme
```

## How timing works

`narration/lines.json` is the only place narration is written. `scripts/narrate.sh` voices it,
`scripts/build.mjs` aligns each line's words with local whisper.cpp (medium or larger; base
misaligned a line) and writes `timing.js` (`window.WT`), which every scene reads
for its line starts and cue words. It then generates `index.html` from
`scripts/index.template.html` with the narration, the music bed (trimmed from its head so its
ending lands on the last frame) and a click one frame after every on-screen click. Changing the
voice or a line is `scripts/narrate.sh` then `node scripts/build.mjs`; no scene holds a
narration time.

Every UI scene is generated from a `scenes/*.json` shot list by `scripts/scenes.mjs`
(runtime in `scripts/scene-runtime.js`, styles in `scripts/scene.css`): edit the spec, not the
generated HTML. A stage is one window; its `kind` ("site" or "admin") picks the chrome that says
which view this is, and `cursor.label` names who is acting. The opening card, the title and the
button morph are hand-written compositions.

## What is real and what is not

Every editor screen is a screenshot of this plugin, or of stock WordPress, running in wp-env.
The reader's view of the live site is a mockup (the brand team's Northgate Daily design, rendered
from `capture/mockup.html` with the same article text). The demo content (Northgate Daily, the
bridge story, the colleague Jordan Lee) is fictional. The window chrome, the labelled pointer and
the highlight rings are drawn over the captures; the captures themselves are untouched. Where
something shown is not exactly what the capture held, the frame says so (the CLI scene's
*Output trimmed*). [SCRIPT.md](SCRIPT.md) lists all of it.
