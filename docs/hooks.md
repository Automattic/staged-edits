# Actions and filters

Part of the [Staged Edits documentation](README.md). New to the plugin? Start with the [README](https://github.com/Automattic/staged-edits/blob/main/README.md).

Every action and filter the plugin fires, with its arguments, and the function that says whether a post is a staged copy.

The plugin implements no notification and no audit log of its own. These hooks are the seam for a site that wants either. Each has been available since the plugin's first release unless it says otherwise.

## Actions

```php
do_action( 'staged_edits_staged_created',       int $staged_copy_id, int $live_id, int $user_id );
do_action( 'staged_edits_staged_edited',        int $staged_copy_id, int $live_id, int $user_id );
do_action( 'staged_edits_write_staged',         int $staged_copy_id, int $live_id, string $channel, int $user_id );
do_action( 'staged_edits_staged_via_backstop',  int $staged_copy_id, int $live_id, int $user_id );
do_action( 'staged_edits_stage_refused',        int $live_id,        string $channel, int $user_id );
do_action( 'staged_edits_write_blocked',        int $staged_copy_id, int $live_id, string $channel, int $user_id );
do_action( 'staged_edits_staged_status_reverted', int $staged_copy_id, int $live_id, string $attempted_status, int $user_id );
do_action( 'staged_edits_scheduled_publish_ran',     int $live_id, int $staged_copy_id, string $scheduled_for, int $late_by, int $user_id );
do_action( 'staged_edits_scheduled_publish_refused', int $staged_copy_id, int $live_id, string $reason, ?WP_Error $error, int $user_id );
do_action( 'staged_edits_published_via_carveout', int $live_id,      string $channel, int $user_id );
do_action( 'staged_edits_staging_write_failed', int $live_id,        string $reason,  int $user_id );
do_action( 'staged_edits_drift_overridden',     int $staged_copy_id, int $live_id, int $user_id, string $confirmed, string $drift_kind );
do_action( 'staged_edits_merge_completed',      int $live_id,        array $payload );
do_action( 'staged_edits_staged_stranded',      int $staged_copy_id, string $reason, int $live_id );
do_action( 'staged_edits_staged_recovered',     int $staged_copy_id );
do_action( 'staged_edits_meta_keys_dropped',    int $staged_copy_id, array $keys, int $user_id );
```

`$user_id` is the current user when the action fires, and `0` when nobody is logged in. The one exception is `staged_edits_scheduled_publish_ran`, where it is the person who scheduled the publish.

`staged_edits_write_staged` fires every time a write is diverted into a staged copy, whatever transport it came from. That is the first save; a later one is refused rather than diverted, and fires `staged_edits_write_blocked`. It adds to `staged_edits_staged_created` and `staged_edits_staged_edited` rather than replacing them: a diverted write is a save of the staged copy, so those fire too. Its argument order matches theirs deliberately, so a handler copied between them reads the same posts. What it carries that they cannot is the channel, which is the difference between an editor staging a change and an integration finding its first write staged.

`$channel` is one of `rest-cookie`, `rest-token`, `xmlrpc`, `classic`, `cli`, `cron`, `quickedit`, or `internal`. It is best-effort: core exposes no request origin at this seam, so each is inferred from a constant, a request header, or the admin page in play. `rest-cookie` is a logged-in browser session, however its `wp_rest` nonce was sent. `rest-token` covers application passwords, OAuth, and anything else that is not one, which are not reliably distinguishable from each other here. The channel mostly labels an event. It only decides anything on a first save to a published post, by a logged-in user who lacks the direct-publish capability, on a post that can be staged and has no staged copy yet (a write with nobody logged in, or by someone holding the capability, publishes before the channel is read, as [Who stages, and who publishes](who-stages.md) describes). For that save, `quickedit` is refused rather than staged, `rest-token`, `xmlrpc` and `cli` publish through the programmatic first-save seam while it is open, and every other channel stages.

`staged_edits_staged_via_backstop` fires when a save was staged by the 409 backstop rather than the staging route, and only where that route was available to the saver. It means the editor's own protocol did not run. On a healthy site it never fires.

`staged_edits_stage_refused` fires when a write that would have staged was refused instead, currently only on the `quickedit` channel. Nothing was written on either side.

`staged_edits_write_blocked` fires on two refusals, both with nothing written on either side. A write to a published post that already has a staged copy is the first, and the published post is unchanged and so is the copy, which is the point. A write giving the staged copy itself any status but staged or trash is the second: left alone, that write would take the copy out of containment entirely, publishing it as an ordinary post of its own while the post it stages sits untouched. `$live_id` is `0` on this second trigger only when the published post it staged is already gone. This is the event to watch to find out which of your integrations a staged copy is standing in front of, and it fires on every transport, including one with no authenticated user behind it:

```php
add_action(
	'staged_edits_write_blocked',
	function ( $staged_copy_id, $live_id, $channel, $user_id ) {
		error_log( "staged-edits: write to {$live_id} via {$channel} refused; copy {$staged_copy_id}" );
	},
	10,
	4
);
```

`staged_edits_staged_status_reverted` fires when a staged copy's status was put back after something changed it outside `wp_insert_post()`. It is the twin of `staged_edits_write_blocked` for the one path a refusal cannot reach: `wp_publish_post()` writes the status column with a query of its own, so the copy is repaired rather than stopped, and by the time this fires it is staged again and the published post was never involved. Cron calls that function for a scheduled post, so `$user_id` is `0` on that route. Subscribe to it to find whatever is reaching for staged copies:

```php
add_action(
	'staged_edits_staged_status_reverted',
	function ( $staged_copy_id, $live_id, $attempted_status, $user_id ) {
		error_log( "staged-edits: copy {$staged_copy_id} was given {$attempted_status}; put back" );
	},
	10,
	4
);
```

`staged_edits_meta_keys_dropped` fires when a staged copy's own save carried a meta key outside the staged set. The save is not refused for it -- `meta` is the one locked field that is stripped rather than refused, described under [REST API](rest-api.md) -- so this is the one place a site sees that the key did not follow the rest of the save onto the copy.

`staged_edits_published_via_carveout` fires on every use of the programmatic first-save seam. The plugin logs nothing itself, so this is where a site sees the seam being used:

```php
add_action(
    'staged_edits_published_via_carveout',
    function ( $live_id, $channel, $user_id ) {
        error_log( "staged-edits: post {$live_id} published via {$channel} by user {$user_id}" );
    },
    10,
    3
);
```

`staged_edits_staging_write_failed` fires when a first write should have been staged and could not be. The whole update is aborted, so the published post is unchanged and no copy is left holding half a change. The caller receives core's `empty_content` failure, whose message is wrong by construction; `$reason` is the real one. It is the error code from creating the copy or from writing to it, or `staged_edits_merge_in_progress` when the post was being published at that moment. `$live_id` can be `0` in that last case.

`staged_edits_drift_overridden` fires only when a merge proceeds over a change made after staging began. It is the one moment the plugin knowingly overwrites somebody else's edit. `$confirmed` is the state token the editor sent back, naming the exact published state -- content included -- they were shown; `$drift_kind` is `content`, `other`, or `unknown` (below).

`staged_edits_merge_completed` fires once per applied merge, after the staged copy is gone. Its payload carries what nothing can read back afterward:

```php
array(
    'staged_copy_id' => 456,                    // the staged copy, now deleted
    'snapshot_id'    => 789,                    // revision holding the pre-merge published content
    'staged_by'      => 12,                     // who staged it (not the post's author; 0 if nobody was logged in)
    'forked_at'      => '2026-08-13 21:28:06',  // when staging began (GMT)
    'merged_by'      => 12,                     // who published it
    'drifted'        => true,                   // had the published post moved
    'override'       => 'e3b0c44298fc1c14...',  // the state token confirmed against, or ''
    'drift_kind'     => 'content',              // 'content', 'other', or 'unknown' when it drifted
    'revisions'      => array( 15, 16, 17 ),    // staged revisions adopted
    'attachments'    => array( 44 ),            // media moved to the published post
    'scheduled_for'  => '2026-09-22 09:00:00',  // GMT time this was scheduled to run at, or '' when it was not scheduled
)
```

`snapshot_id` is the revision to restore to if a merge turns out to have been wrong. `drifted` with `override` records whether the person publishing was shown someone else's change and confirmed past it. `drift_kind` says what that change actually was: `content` means the published post's title, content, or excerpt moved -- the one thing this merge could have overwritten; `other` means something else changed, such as a category, that the merge never writes and could not have overwritten; `unknown` means the copy predates the fingerprint this distinction relies on and was never backfilled, so the plugin cannot tell the two apart and treats it as it always has.

`staged_edits_staged_created` and `staged_edits_staged_edited` fire on `save_post` for a staged copy: the first when the copy is created, the second on every save after. Neither fires for an autosave.

`staged_edits_scheduled_publish_ran` fires after a scheduled publish has been applied. `$scheduled_for` is the time it was set for, in GMT, and `$late_by` is how many seconds after that it ran.

`staged_edits_scheduled_publish_refused` fires when a scheduled publish could not be kept. The copy is kept and its schedule is cleared. `$reason` is one of:

| Reason | What happened |
| --- | --- |
| `not_staged` | The scheduled post is no longer a staged copy. |
| `disabled` | Staging was switched off with `staged_edits_is_enabled` when the time came. |
| `no_live_post` | The published post could not be found. |
| `not_published` | The post the copy stages is no longer published. |
| `stranded` | The copy is marked as unable to publish. |
| `merge_stranded` | An interrupted publish of the same post is stranded past its attempt budget. |
| `actor` | The person who scheduled it no longer exists or can no longer publish the copy. |
| a `WP_Error` code | The publish itself refused, most often with `staged_edits_drift`. `$error` is that error. |

`staged_edits_staged_stranded` fires when a staged copy can no longer be published because the post it stages was unpublished or deleted. `$reason` is `unpublished` or `deleted`. `staged_edits_staged_recovered` fires when that post is published again and the copy can be published as normal.

### Internal

`staged_edits_resume_merge` (`int $live_id, int $staged_copy_id, string $phase`) is how the plugin restarts an interrupted publish, and the plugin is its only intended listener. It is listed so that it is not mistaken for an event: do not fire it, and do not rely on its arguments.

## Filters

```php
// Stage edits to published posts. Return false to stop new staging. Posts that
// already have a staged copy stay locked until it is published or discarded.
apply_filters( 'staged_edits_is_enabled', bool $enabled );

// Whether this user's saves may publish this post directly rather than stage.
// Three answers: null, false, true. See below.
apply_filters( 'staged_edits_can_publish_directly', ?bool $decision, int $post_id, int $user_id );

// Whether a programmatic first save stages instead of publishing.
// Return true to close the seam site-wide. Default false.
apply_filters( 'staged_edits_enforce_programmatic_first_save', bool $enforce, int $live_id );

// Allow a merge. Return a WP_Error to veto it before anything is written.
apply_filters( 'staged_edits_pre_merge', bool $allowed, int $live_id, int $staged_copy_id );

// Let a scheduled publish proceed over drift. The default is the site's
// scheduled_publish_overrides_drift config (docs/vip-integration.md), and false
// when that is unset: refuse, keep, and mark the copy, the same as an unattended
// run with nobody to confirm past it.
apply_filters( 'staged_edits_scheduled_publish_overrides_drift', bool $override, int $staged_copy_id, int $live_id, string $drift_kind );

// The post types whose published posts are staged. Default: every post type
// that appears in the REST API. Removing a type makes its saves publish
// immediately, as core does.
apply_filters( 'staged_edits_post_types', string[] $post_types );

// Which of core's revision screens reviews a staged change: 'editor' (the
// in-editor revisions view, the default on WordPress 7.0 and later) or
// 'classic' (core's compare screen, the default before 7.0). Any other value
// is treated as 'editor'. Since 0.2.0.
apply_filters( 'staged_edits_review_surface', string $surface );
```

`staged_edits_pre_merge` runs after the drift check and before anything is written. Returning a `WP_Error` refuses the publish with that error. Returning anything else that is not `true` refuses it with `staged_edits_merge_vetoed` and HTTP 409.

`staged_edits_scheduled_publish_overrides_drift` only runs when a scheduled publish meets drift. [Publishing at a set time](publishing.md#publishing-at-a-set-time) has an example.

`staged_edits_can_publish_directly` answers in three states, because a site needs to be able to say yes as well as no:

- **`null`**, the default, falls through to the `staged_edits_publish_directly_posts` capability, which no role holds by default. Whoever holds it publishes without staging, and everyone else stages.
- **`false`** forces staging, whatever the user's role says, including a role that has been granted the capability.
- **`true`** grants the bypass per post, to a user who does not hold the capability. This is how an integration keeps publishing: answer for its own account, rather than granting the capability to a role every human shares.

```php
add_filter(
    'staged_edits_can_publish_directly',
    function ( $decision, $post_id, $user_id ) {
        $sync = get_user_by( 'login', 'acme-sync' );

        if ( ! $sync || $sync->ID !== $user_id ) {
            return $decision;
        }

        // Scoped to the application password it authenticates with, so a
        // stolen browser session is not the same key.
        return null !== rest_get_authenticated_app_password();
    },
    10,
    3
);
```

Decide from server-derived facts only: the user, the post, the site's own configuration. Never from anything the request controls, such as a User-Agent string, a custom header, or a query argument, because any caller can send those. The signature carries no channel for the same reason: this filter also answers on the screens that render the editor's chrome, and a per-transport answer would make the interface say one thing and the write path do another.

**A grant is entry, never exemption.** It decides first saves. Once a post has a staged copy, a write to its title, content, or excerpt is refused regardless of what this filter returns.

One filter answers this question, and every surface that asks reads the same answer: the editor's context, the posts list, the save seam, and the write guard.

## Identifying a staged post

A staged copy is a real post row, so `save_post`, `wp_after_insert_post`, and `transition_post_status` all fire for staged writes. Code that should only react to published content can exclude them:

```php
add_action( 'save_post', function ( $post_id, $post ) {
    if ( function_exists( 'StagedEdits\is_staged' ) && StagedEdits\is_staged( $post ) ) {
        return;
    }

    // ... your integration
}, 10, 2 );
```

The `function_exists()` guard keeps the integration working if this plugin is deactivated.
