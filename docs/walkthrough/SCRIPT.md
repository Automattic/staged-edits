# Staged Edits walkthrough: script

Narrator: ElevenLabs **Alice** (`Xb7hH8MSUJpSbSDYk0k2`), `eleven_turbo_v2_5`. Music and effects: ElevenLabs (`narration/sound.json`).
The spoken lines live in `narration/lines.json`; this is the readable copy with what is on screen. Running time 1:50.

This is the second cut, after the VIP brand review (VIPBRAN-1076): no on-screen copy beside the
demo, one window centred with one highlight at a time, the "Save = publish" statement first, and
every view labelled in its own window chrome (light bar with the site's address for the public
site, dark bar with wp-admin for anything an editor sees; a labelled pointer says who is acting).

## Act 1: the problem, in one line

| Scene | Narration | On screen |
| --- | --- | --- |
| a1-open | Until now, Save also meant publish, which makes it hard to save work-in-progress updates to a post that's already live. | Dark card: the real stock **Save** button, then **= publish**. At "already live", the published post in the reader's browser (the Northgate Daily live-site mockup). |
| a1-edit | An editor starts an update, leaves a note to check the date, and saves to keep their place. | The real editor (stock WordPress, 8891): the unfinished sentence typed onto the first paragraph, the note ringed, the **Editor** pointer to **Save**, WordPress's own "Post updated." |
| a1-reader | Every reader gets it, on the published post. | The live site: the unconfirmed date and the bracketed note on the published post, ringed. |

## Act 2: the turn

| Scene | Narration | On screen |
| --- | --- | --- |
| a2-turn | Introducing Staged Edits, from WordPress VIP. | VIP logo, "Introducing", **Staged Edits**, "from WordPress VIP". One impact sound. |
| a2-button | Save as often as you need. | The real **Save** button becomes the real **Stage changes** button. Music enters here. |
| a2-stage | Your changes are staged, and the published post stays exactly as it is, until someone deliberately publishes them. | Staged Edits on (8890): the *same* sentence typed, **Stage changes** clicked, the plugin's notice "Your edit was staged instead of updating the published post…". Then the live site: unchanged, the first paragraph ringed. |

## Act 3: the walkthrough

| Scene | Narration | On screen |
| --- | --- | --- |
| a3-copy | The change now lives on a private staged copy. When the date is confirmed, the editor finishes the update there, and saves. It stays staged. | Window **Staged copy**: the placeholder sentence selected and replaced with the confirmed one, **Save changes**, the plugin's "Changes staged." |
| a3-review | Anyone who can edit the post can review it in WordPress's own revisions view, with the change marked on the block that carries it. | The Summary panel's **Staged** link → window **Revisions**: WordPress's in-editor revisions view, the modified block ringed. |
| a3-drift | Meanwhile, a colleague files the published post under Transportation. When the editor goes to publish, Staged Edits stops, and says what changed. | Window **Jordan Lee** (a second user on the published post): the plugin's lock notice, the **Jordan Lee** pointer checks **Transportation**, "Post updated." Then window **Staged copy**: the editor clicks **Publish changes**, "The published post changed" dialog. |
| a3-publish | The words weren't touched, so publishing won't undo that update. They confirm, and the staged update goes live. The post keeps its address, date, and comments. | The dialog's own words ringed, **Overwrite and publish**, "Your staged changes are published. The post kept its URL, date, and comments." Then the live site with the confirmed update, filed under Transportation. |
| a3-sched | A change can also wait. This detour notice is staged, and scheduled for Monday at six. When the time comes, the same checks run before it publishes. | A detour sentence staged on the published post, the **Publish at** picker set to December 21, 2026 6:00 am (a Monday), **Schedule**, the row and notice, then window **Posts list**: "Staged changes, Scheduled for December 21, 2026 6:00 am", with the list's **Staged changes** view beside All and Published. |
| a3-cli | From the command line, WP-CLI sees every staged copy and its state, and can schedule, publish, or repair them. | Terminal: `wp staged-edits list --format=yaml` (this post's entry; 35 others trimmed, tagged on screen), then `wp help staged-edits`. Output verbatim from wp-env. |
| a3-discard | And if a change shouldn't go out at all, discard it. The published post never changes. | **Discard staged changes** → the plugin's confirmation ("…cannot be restored, and the published post keeps serving what it serves now.") → the live site with no detour sentence. |


## Illustrative, staged for the camera, or fictional

- **Fictional demo content:** Northgate Daily, the bridge story, the detour, and the demo user Jordan Lee (an editor account created by `capture/setup.sh`, removed by `teardown.sh`).
- **The live site is a mockup:** every reader's view is `capture/mockup.html`, a rebuild of the "Northgate Daily" live-site graphic the VIP brand team supplied with their review, rendered by `capture/mockup.mjs` with the same article text the real editor captures carry (`captures/site-*.png`). The stock theme's front end is no longer shown.
- **Window chrome is drawn:** the bar above every capture (the `northgatedaily.com` address, the view label) is the film's, not the browser's. The captures inside are untouched.
- **Drawn pointer:** an arrow with the actor's name (Editor, Jordan Lee), drawn over the captures where a real click happened. Screenshots have no cursor.
- **Highlight rings:** the gold ring and the light dim outside it are overlays; nothing in a capture is retouched.
- **CLI output trimmed:** the list shows this post's entry; 35 entries from other test posts on the dev site are summarised in one line. Tagged *Output trimmed* on screen. Command typing is animated; the output is verbatim.
- **Two sites:** Act 1's editor runs on the 8891 site (stock WordPress, plugin inactive); everything after the turn runs on 8890 with the same post.
- **Sound:** clicks and the title impact are generated effects placed on real on-screen clicks.

## Built but not shown

Quick Edit's refusal, the classic editor path, REST and integration refusals (409 `staged_edits_live_locked`), the posts-list **Edit staged changes** row action, *Compare as text*, two editors sharing one copy, a scheduled run actually firing, and drift in the words themselves (that needs a database-level write to produce, so it was left out rather than faked).

## Not built, not shown

Workflows and the Safe Publish hook do not appear.
