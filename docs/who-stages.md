# Who stages, and who publishes

Part of the [Staged Edits documentation](README.md). New to the plugin? Start with the [README](https://github.com/Automattic/staged-edits/blob/main/README.md).

Which saves to a published post are staged, which are refused and which publish, and what that means for code that writes to published posts.

Two rules, in this order.

## Once a staged copy exists, the staged copy owns those three fields

A write that would change the title, content, or excerpt of a published post that has a staged copy is **refused**. On any transport: the block editor, the classic editor, Quick Edit, WP-CLI, XML-RPC, an application password or OAuth client, or a plugin calling `wp_update_post()`. Whatever the writer's capability, whatever status the same write asks for, and whether or not anyone is logged in. Nothing is written on either side, and the published post keeps serving.

Nothing exempts this. Not a role, not a capability grant, not a filter. The plugin's own publishing write is the single exception, and it is scoped to the one post it is publishing.

The refusal is `staged_edits_live_locked`, HTTP 409, over REST and the staging route. 409 rather than 403 because nothing is wrong with the caller: the post is in a state that has to be resolved, and the same request succeeds once it is. Its error data carries `live_id`, `staged_copy_id`, and `edit_url`.

Some things follow that are easy to miss:

- **It is scoped to three fields, not to the post.** A write that touches no staged field (terms, meta, slug, a featured image, a sticky toggle) applies to the published post exactly as core, with no staging, no refusal, and no events. That is deliberate, and load-bearing: those fields cannot live on a staged copy at all, so the published post is the only place to change them. A write carrying both kinds is refused whole rather than half-applied.
- **The published post is never edited from a distance.** This rule used to divert instead of refuse: the write's staged fields were redirected into the copy and answered 200. It was withdrawn because the value being diverted is composed against the *published* row. Someone editing the published post is reading published words, so their save carries the published body with one change in it, and that body has never seen the staged edits. Writing it into the copy reverted all of them. Since `post_content` is a single field, one edited paragraph replaced the whole staged body. Making the divert safe would mean merging two bodies of text, which is a diff tool this plugin does not have.
- **It does not depend on staging still being available.** The lock is a fact about the copy, not about the settings that allowed it to be made. Turning staging off with `staged_edits_is_enabled`, turning revisions off for the post or its type, or writing from inside an autosave request does not release it. Only publishing or discarding the copy does.
- **A status change riding along does not carry the edit through.** A write that changes a staged field and also asks for `private`, `draft`, `pending`, or `future` is refused whole. A write that changes only the status still applies, so a post with a staged copy can be unpublished, scheduled, or trashed as usual.
- **A refusal changes nothing, so it cannot register as drift.** The published post's `post_modified` is untouched, so a refused write never makes the next publish ask about a change that did not happen.
- **The staged copy cannot be left in any other status, by any transport.** Trash discards it, through the same posts-list action as always; nothing else publishes it except the merge. A write that tries is refused whole and announced on `staged_edits_write_blocked`, the same as a write to the published post. One path is repaired rather than refused: `wp_publish_post()` writes the status column directly and never reaches the hook the refusal lives on, so a copy it publishes is put back and `staged_edits_staged_status_reverted` says so. That is the function cron runs for a scheduled post, and it is public API any plugin may call.

## Before there is a copy, the first save decides

The question is answered per post: does this user hold `staged_edits_publish_directly_posts`?

**No role holds it by default.** The plugin ships the capability granted to nobody, so on a fresh install every save to a published post stages, whoever makes it. An administrator gets the same staged copy a contributor does. Granting the capability is how a site names its exceptions:

```php
get_role( 'editor' )->add_cap( 'staged_edits_publish_directly_posts' );
```

**That includes network super admins.** On multisite, WordPress treats a super admin as holding every capability whether or not anything grants it. This one is the exception: a super admin stages like everyone else until the capability is granted to their role or their user, or the filter below answers `true` for them.

Each post type has its own, built from the type's own publish capability, so a grant on posts is not silently a grant on pages: `publish_pages` gives `staged_edits_publish_directly_pages`, and a type declaring `capability_type => 'brief'` gives `staged_edits_publish_directly_briefs`.

It is the plugin's own capability rather than the post type's `publish_posts`, which decided this until now, because the two answer different questions. `publish_posts` asks whether this user may put content in front of readers at all, and every editor and author holds it. This asks whether their ordinary save may go straight to readers with no staged copy in between. A site that installs this plugin has already said the answer is usually no, and a typo fix that does not need staging is a smaller exception than a role.

- **A user holding the capability** publishes, exactly as without the plugin. Staging is theirs to ask for: **Stage changes** in the editor's Summary panel carries whatever they have typed, unsaved included, onto a staged copy without touching the published post, and the same action on the posts list starts a copy from the list.
- **Everyone else stages**, in the block editor and the classic editor alike. Their save writes to a private staged copy instead of the published post, they land on that copy and are told why, and every later save continues it. This needs no setup and no interface: in the block editor their primary button says **Stage changes** and does exactly that, and in the classic editor the save arrives on the staged copy with a notice saying where it went. Once a copy already exists, the button reads **Save** instead, for everyone: the title, content, and excerpt are refused whoever tries to save them, so "Stage changes" would promise the one thing that click cannot do, and saving is disabled outright while any of those three is dirty. The title cannot be typed into on that screen, and the excerpt field is not shown there at all. Everything else on that screen -- the slug, publish date, author, categories, tags, and featured image -- cannot be staged, so it still saves from there, straight to the published post, exactly as the warning notice on that screen says. If a save changes one of them alongside a word that should stage, the refusal names it and offers **Undo those changes**, which puts the field back to its saved value so the save can go through without anyone having to remember what it was.
- **Quick Edit refuses.** Its row is rebuilt from the published post, so a staged Quick Edit would redisplay the old title with no path to the copy: an edit that looks like it vanished. Instead nothing is written on either side, and the row shows a message pointing to the editor. The refusal is keyed on whether the save would stage, not on the capability, so a user holding it is refused too when the post already has a staged copy.
- **A write with nobody logged in** publishes, as core does. Cron, an importer, or code running as user 0 has no capability to read and no person waiting on a staged copy. Once the post has a copy, the first rule governs these writes like every other.
- **A programmatic write by a user without the capability** publishes, and says so. That is the seam below, and with no role holding the capability by default it is the path most programmatic writes take.
- **Anything else stages**, including a transport the plugin could not identify. A front-end editor, a custom admin screen, or a plain `wp_update_post()` by a logged-in user stages rather than publishes, because a default that published would be the hole this rule exists to close.

A site that wants staging even for the users it granted, belt and braces, filters the bypass off:

```php
add_filter( 'staged_edits_can_publish_directly', '__return_false' );
```

## The programmatic first-save seam

A first write to a post that has no staged copy, made by a user without the direct-publish capability, arriving over REST with a token (application password, OAuth), XML-RPC, or WP-CLI, publishes as core does. Since no role holds that capability by default, this covers most programmatic writes, an administrator's included.

It is open by default deliberately. Closing it by default would divert the writes of every sync plugin, headless publisher, and scheduled script already running as a low-capability user into staged copies nobody asked for and nobody is watching.

The price is disclosed rather than hidden. Every use of the seam fires `staged_edits_published_via_carveout` naming the channel and the user, and one filter closes it site-wide:

```php
add_filter( 'staged_edits_enforce_programmatic_first_save', '__return_true' );
```

**The seam reopens.** Containment is scoped to the copy, so publishing or discarding a staged copy returns that post to its first-save state, where the carve-out applies again. A post is not permanently closed by having been staged once. Closing the seam with the filter is the remedy for a site that needs it shut.

The plugin ships no log of its own, so on a default install the seam's use leaves no trail unless something is listening. The [Actions](hooks.md#actions) section carries a subscriber to paste in.

## What this means for an integration

An integration that writes the title, content, or excerpt of a published post which happens to have a staged copy has that write refused. Its content does not reach readers until someone clears the copy.

There is no filter for this, by design: the first rule above has no exemptions. Over REST the refusal is `staged_edits_live_locked` with HTTP 409, which a client can match on. From WP-CLI, XML-RPC, or an in-process `wp_update_post()` it is core's own `empty_content` failure, whose message names the wrong problem — the universal abort inside `wp_insert_post()` carries no error of its own. On the command line the plugin prints a warning of its own ahead of it, naming the post, the staged copy in the way, and the command that publishes it. Subscribe to [`staged_edits_write_blocked`](hooks.md#actions) for the real reason on every transport.

This is louder than what it replaced, and deliberately so. It used to be an ordinary 200 with the write folded into the staged copy, which kept integrations quiet by spending somebody's staged work: the write had been composed against the published content, so it reverted every staged change it did not carry.

Writes that touch none of the three staged fields — terms, meta, slug, featured image — are unaffected and never were.

The remedy is to publish or discard the staged copy. The post returns to its first-save state.

That is the whole list, and it is worth being clear about what is not on it. Turning staging off with `staged_edits_is_enabled` stops new copies being made, and leaves the posts that already have one locked. Granting the integration's account the direct-publish bypass with `staged_edits_can_publish_directly` does not help here. It decides first saves, and a granted account writing to a post that already has a copy is refused like any other. There is no setting that lets a caller write past a staged copy.

A site that runs integrations against published content should decide about this before adopting the plugin, not after.
