# Concepts

Part of the [Staged Edits documentation](README.md). New to the plugin? Start with the [README](https://github.com/Automattic/staged-edits/blob/main/README.md).

The words the plugin uses, what happens to a change from staging to publishing, and which parts of a post can be staged.

## Vocabulary

These are the words the interface and the code use, one per thing.

| Term | Means | Where it is used |
| --- | --- | --- |
| **published post** | The post readers see. Keeps its ID, URL, date, author, comments, and terms throughout. | Everywhere. Never "live post" in an editor-facing string. |
| **staged** | The state: a change that exists, is complete, and is waiting for a deliberate act to go live. | The post status, short labels, and sentences alike. |
| **staged copy** | The private post row holding the change. | Code and docs: `Staged_Copy_Repository`, `$staged_copy`, `_staged_edits_staged_copy_id`. |
| **publishing** | Applying the staged copy's content to the published post, then deleting the copy. | Everywhere. Never "merging" in an editor-facing string. |
| **drift** | The published post changed after the copy was staged, so publishing would overwrite someone else's edit. | Code and docs only. Editors are told what happened, not the word. |
| **stage changes** | The deliberate act: starting a staged copy when your save would otherwise publish. | The editor's Summary panel and the posts list row action, as a verb. |
| **publish directly** | Writing to a published post without staging the change. The capability deciding it is granted to no role by default, and on multisite a network super admin does not hold it until it is granted. | `staged_edits_publish_directly_posts` on a role, `staged_edits_publish_directly` resolved per post, `staged_edits_can_publish_directly` to filter it. |

## How it works

1. A change is staged: automatically on save for anyone without the direct-publish capability, which by default is everyone, or by choosing **Stage changes** for someone who holds it.
2. The staged copy is a private post holding the change. The published post stays editable for everything the copy cannot hold — terms, featured image, slug, meta — and says so: opening it shows a notice naming whose staged changes are waiting, locks the canvas and the title, takes the excerpt field off the screen, states that all three are edited on the copy, and names the fields — slug, publish date, and author among them — that cannot be staged and so go live at once when saved from that screen.
3. They keep editing. Every save is an ordinary WordPress revision on the staged copy, with its own author and timestamp.
4. Anyone with permission reviews the change in the editor's own revisions view, which shows the staged words against the words as published, marked on the blocks that carry them. It is core's screen with the parts that do not apply to a staged copy taken out: there is no timeline to scrub, because a staged copy has two states rather than a history, and no sidebar, because it listed those same two states. That view diffs blocks, so a change to only the title or the excerpt does not show there; when either changed, **Compare as text** is offered alongside it, opening core's classic compare screen instead — the one core surface that diffs those fields too. Below WordPress 7.0, where the in-editor view does not exist yet, that classic screen is the review itself, reached the same way review always is.
5. Publishing applies the staged content to the published post, adopts the staged revisions into its history, and removes the staged copy.

The published post keeps its ID, URL, publish date, author, comments, terms, and featured image throughout. Only the title, content, and excerpt change.

## What can be staged

Title, content, and excerpt.

Everything else, including status, slug, publish date, author, terms, and featured image, is copied to the staged copy for fidelity but locked. Locked means two different things, and it is worth knowing which. The copy's **status** is locked on every transport: nothing but publishing or discarding takes a copy out of the staged status. The rest are locked **in the editor and over REST**, where a change is refused with `staged_edits_field_locked`. A write from WP-CLI, XML-RPC, or a plugin's `wp_update_post()` can still set a slug, date, or author on the copy. It is inert there: publishing writes only the title, content, and excerpt, so nothing else set on a copy can reach the published post. Changing any of them means editing the published post directly, which takes effect immediately — and stays available while a staged copy exists, since the published post is the only place those changes can be made. The published post's own editor notice names this while a staged copy exists, so the risk is visible rather than assumed.

The staged copy's own screen does not offer these fields to begin with. The controls for the slug, publish date, author, template, format, discussion, featured image, categories, tags, and page attributes are taken off the Summary panel entirely, rather than left on screen only to be refused when the copy is saved — a value like the copy's own internal slug is not one an editor should have to look at, let alone remember to put back. The **Published post** row says where those settings live instead, and links there. The classic editor takes the same controls off its own screen, the same way, for the same reason. Its Publish box has no entry for the staged status, so whichever of its buttons is pressed on a staged copy saves the copy and leaves it staged; publishing happens in the block editor, as the notice above the classic editor says.

This is a deliberate limit rather than an unfinished one. The review surface is core's revision screen, and core revisions only store those three fields. Staging a term change would mean staging something the review cannot show and the pre-publish snapshot cannot roll back.

A [scheduled publish time](publishing.md#publishing-at-a-set-time) is not staged either, for the same reason the publish date itself is not: it lives beside the copy, in its own meta, never on a field the merge or the review surface has any idea what to do with.
