# Staged Edits walkthrough: script

Narrator: ElevenLabs **Alice** (`Xb7hH8MSUJpSbSDYk0k2`), `eleven_turbo_v2_5`. Music and effects: ElevenLabs (`narration/sound.json`).
The spoken lines live in `narration/lines.json`; this is the readable copy with what is on screen. Running time 2:04.


## Act 1: save and surprise (stock WordPress)

| Scene | Narration | On screen |
| --- | --- | --- |
| a1-live | This post is already live, and it needs a change. In WordPress, the moment you save, every reader sees it. | Stock WordPress (8891). The published post in a logged-out reader's view. “This post is live.” Chip: Every reader sees this. |
| a1-edit | An editor starts an update. The date isn't confirmed yet, so they leave a note to check it, and save to keep their place. | The real editor: the unfinished sentence typed onto the first paragraph, pointer to **Save**, WordPress's own “Post updated.” |
| a1-reader | And that's what readers get: the unconfirmed date, and the note, on the published post. | The reader reloads: the placeholder sentence is on the published post. Chip: Published to every reader. |
| a1-gap | Preview only shows the editor's own screen. There's no saved version anyone can review first. In WordPress, saving is publishing. | The editor's screen and the reader's view with the real Save button between them, “Nothing saved in between”, then **[Save] = publish**. |

## Act 2: the turn

| Scene | Narration | On screen |
| --- | --- | --- |
| a2-turn | Introducing Staged Edits, from WordPress VIP. | VIP logo, “Introducing”, **Staged Edits**, “from WordPress VIP”. One impact sound. |
| a2-button | Save as often as you need. | The real **Save** button becomes the real **Stage changes** button. Music enters here. |
| a2-stage | Your changes are staged, and the published post stays exactly as it is, until someone deliberately publishes them. | Staged Edits on (8890): the *same* sentence typed, **Stage changes** clicked, the plugin's notice “Your edit was staged instead of updating the published post…”. Then the reader's view: unchanged. Chip: Published post unchanged. |

## Act 3: the walkthrough

| Scene | Narration | On screen |
| --- | --- | --- |
| a3-copy | The change now lives on a private staged copy. When the date is confirmed, the editor finishes the update there, and saves. It stays staged. | On the staged copy: the placeholder sentence selected and replaced with the confirmed one, **Save changes**, the plugin's “Changes staged.” |
| a3-review | Anyone who can edit the post can review it in WordPress's own revisions view, with the change marked on the block that carries it. | The Summary panel's **Staged** link → WordPress's in-editor revisions view, one block marked modified, the added words highlighted. |
| a3-drift | Meanwhile, a colleague files the published post under Transportation. When the editor goes to publish, Staged Edits stops, and says what changed. | A second user (Jordan Lee) on the published post: the plugin's lock notice, then **Transportation** checked and saved. The editor clicks **Publish changes**: “The published post changed” dialog. Chip: Publish refused. |
| a3-publish | The words weren't touched, so publishing won't undo that update. They confirm, and the staged update goes live. The post keeps its address, date, and comments. | The dialog's own words (“…title, content, and excerpt are unchanged. Publishing will not overwrite that update.”), **Overwrite and publish**, “Your staged changes are published. The post kept its URL, date, and comments.” Then the reader's view with the confirmed update (and Transportation in the byline). |
| a3-sched | A change can also wait. This detour notice is staged, and scheduled for Monday at six. When the time comes, the same checks run before it publishes. | A detour sentence staged on the published post, the **Publish at** picker set to October 26, 2026 6:00 am, **Schedule**, the row and notice, then the posts list: “Staged changes, Scheduled”. |
| a3-cli | From the command line, WP-CLI sees every staged copy and its state, and can schedule, publish, or repair them. | Terminal: `wp staged-edits list --format=yaml` (this post's entry; 35 others trimmed, tagged on screen), then `wp help staged-edits`. Output verbatim from wp-env. |
| a3-discard | And if a change shouldn't go out at all, discard it. The published post never changes. | **Discard staged changes** → the plugin's confirmation (“…cannot be restored, and the published post keeps serving what it serves now.”) → the reader's view with no detour sentence. Chip: Published post unchanged. |


## Illustrative, staged for the camera, or fictional

- **Fictional demo content:** Northgate Daily, the bridge story, the detour, and the demo user Jordan Lee (an editor account created by `capture/setup.sh`, removed by `teardown.sh`).
- **Drawn pointer:** an arrow drawn over the captures where a real click happened. Screenshots have no cursor.
- **CLI output trimmed:** the list shows this post's entry; 35 entries from other test posts on the dev site are summarised in one line. Tagged *Output trimmed* on screen. Command typing is animated; the output is verbatim.
- **a1-gap diagram:** two real captures and the real Save button joined by a drawn arrow.
- **Two sites:** Act 1 runs on the 8891 site (stock WordPress, plugin inactive); everything after the turn runs on 8890 with the same post. The front ends differ slightly (8890's theme header shows a Sample Page link).
- **Sound:** clicks and the title impact are generated effects placed on real on-screen clicks.

## Built but not shown

Quick Edit's refusal, the classic editor path, REST and integration refusals (409 `staged_edits_live_locked`), the posts-list **Edit staged changes** row action, *Compare as text*, two editors sharing one copy, a scheduled run actually firing, and drift in the words themselves (that needs a database-level write to produce, so it was left out rather than faked).

## Not built, not shown

Workflows and the Safe Publish hook do not appear.
