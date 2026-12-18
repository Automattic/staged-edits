# Publishing and discarding

Part of the [Staged Edits documentation](README.md). New to the plugin? Start with the [README](https://github.com/Automattic/staged-edits/blob/main/README.md).

What publishing a staged change does, what stops it, how to publish at a set time, and how to discard a change.

## Publishing a staged change

While a staged copy is open, the editor's own header buttons are renamed and re-aimed: **Publish** becomes **Publish changes** and publishes the change to the live post, and **Save draft** becomes **Save changes**, since a staged copy is not a draft of an unpublished post. Publishing does not ask first. The button says what it does, the Status row beside it reads **Staged**, and every merge writes the published post's previous content as a revision before writing the new one, so the act is undoable from core's own revision screen. What publishing did is said afterward, on the published post it lands on.

Publishing saves first when there is anything unsaved in the editor, because the merge reads the staged copy from the database and words still on screen would otherwise be left behind. If that save fails, nothing is published and the published post is unchanged.

## While a publish is in progress

A publish owns both posts from its first write to its last. Until it finishes, or is repaired if it was interrupted:

- **Publishing again is refused**, with `staged_edits_merge_in_progress` and HTTP 409. A second click cannot restart a publish over one that is part-way through, and the interrupted publish keeps its record of what it had already done.
- **Saves to the staged copy are refused**, with the same code. The publish has already read the copy, so a save landing behind it would be accepted and then deleted with the copy.
- **The staged copy cannot be discarded or trashed.**
- **A save to the published post that would have staged is refused** rather than published. Someone who publishes directly still does, and the [programmatic first-save seam](who-stages.md#the-programmatic-first-save-seam) behaves as it does at any other time.

An interrupted publish resumes when either post is next opened in the editor, or with `wp staged-edits repair` ([Incident procedure](operations.md)). That includes a publish interrupted after it deleted the staged copy and before it recorded that it had finished: recovery closes it out and announces it once.

Only one request can publish a post at a time. With a persistent object cache that is an atomic cache add; without one it is the same database lock WordPress core uses for updates.

## When the published post has changed

If someone changed the published post's title, content, or excerpt after staging began, publishing is refused. The editor is shown what changed, on the live post's revision screen, opened in a new tab so their staged edits survive the trip.

If something else changed instead -- a category, the featured image, the slug -- publishing is still refused, but says so plainly: that update will not be overwritten, because publishing never touches those fields. There is no revision screen to send anyone to in that case, since there is nothing to diff.

Either way, they can confirm and overwrite. The confirmation names the exact published state they were shown -- its content as well as its timestamp -- as one token: if the post changes again in between, or if the words in it change without the timestamp moving at all, the confirmation no longer matches and the merge is refused again.

Every merge writes the published post's previous content as a revision first, so any publish can be rolled back from the core revision screen.

Not everything that can change the published post is caught. A term, meta, or featured-image change made through its own API -- `wp_set_post_terms()`, `update_post_meta()`, `set_post_thumbnail()` -- rather than a post save leaves the row untouched, so there is nothing here to see it move. That is not a gap in what a merge could overwrite: it never writes those fields either.

## Publishing at a set time

A schedule is a deferred **Publish changes**, by a named person, and nothing more: at the set time the same merge runs, as that person, refused for every reason it refuses a click. There is no second publishing path here to keep in step with the first.

Whoever may publish the copy may schedule it -- the same authority `Capabilities::current_user_can_manage()` resolves everywhere else, checked against the published post rather than the copy. The scheduled time lives in its own meta on the copy, never on its `post_date`: that field already means the moment staging began, which `Merge_Marker` records as `forked_at`, and it stays locked for exactly that reason -- scheduling a publish does not change what "staged" already means. The [REST API](rest-api.md#schedule-a-publish) page has the route's errors.

On the staged copy, the Summary panel carries a **Publish at** row beside **Staged changes**. Unscheduled, it reads **Immediately** -- the true answer to what the next **Publish changes** does, not a placeholder for a control nobody has used yet. Opening it offers the same date and time picker core's own Publish row uses, and **Schedule**; once a time is set the row shows it, and the same control offers **Change** or **Clear**. The staged copy's own notice names the scheduled time too, and if a scheduled run was refused, a second notice says when it was due and why -- the published post changed first, the person who scheduled it can no longer publish, the pair is stranded, or staging was off at the time -- without repeating the ordinary drift warning, since a schedule refused for drift already says the more specific version of the same fact. The published post's own notice names the time as well, alongside who staged the change and what is locked here. While a time is set, the primary button reads **Publish changes now**: it still publishes immediately, and says so, because on an ordinary post core teaches that the primary button is how a schedule is confirmed. The posts list reads **Staged changes, Scheduled for** and the time, or, after a refusal, **Staged changes, Schedule stopped**.

Over REST, scheduling and canceling are their own route:

```
POST   /staged-edits/v1/schedule/{id}   { at }
200                              { scheduledFor, scheduledForLocal, scheduledBy }

DELETE /staged-edits/v1/schedule/{id}
200                              { scheduled: false }
```

`at` is ISO 8601; a value with no offset is treated as site-local, exactly as the posts controller's own `date` parameter is. Canceling a copy that was not scheduled is not an error.

**If the published post changed in between**, the default is the same one an unattended run always gets: abort, keep the copy, mark it, and say so -- there is nobody to ask, so nothing is confirmed on a schedule's behalf. The copy is not deleted and not retried; it stays exactly as staged, waiting for a person to review it, reschedule it, or publish it by hand. A site that would rather the staged words win regardless sets the `scheduled_publish_overrides_drift` config once for everyone ([docs/vip-integration.md](vip-integration.md#runtime-config)), or answers `staged_edits_scheduled_publish_overrides_drift`, which wins over the config and can discriminate by what actually changed -- publishing past a category or a featured image while still asking about a change to the words themselves:

```php
add_filter(
    'staged_edits_scheduled_publish_overrides_drift',
    function ( $override, $copy_id, $live_id, $kind ) {
        return 'other' === $kind;
    },
    10,
    4
);
```

Returning `true` proceeds exactly as an editor's own confirmation would: the merge takes its snapshot and fires [`staged_edits_drift_overridden`](hooks.md#actions).

**A late run still publishes.** WP-Cron makes no promise about exact timing, and a schedule that missed its moment by a few minutes on a quiet site is not a schedule that should be abandoned. `staged_edits_scheduled_publish_ran` reports how late a run was; a site that wants a hard cutoff instead reads the scheduled time off the copy's meta inside its own `staged_edits_pre_merge` veto, which already gates every merge, scheduled or not.

**A refusal is not retried.** Once a schedule cannot be kept -- the published post changed and nothing overrode it, the scheduler lost the capability, the pair is stranded, an interrupted publish of the same post is stranded, staging is switched off at the moment it comes due -- it is cleared rather than left to fire again on the next cron tick. The reason is recorded on the copy and on `staged_edits_scheduled_publish_refused`, and the copy reads `schedule-refused` in `wp staged-edits list`. Nothing is republished by turning staging back on: the copy is exactly as it was staged, and someone reschedules it.

**A run that cannot happen *yet* is deferred, not lost.** A merge already in flight on the same post, or an event that somehow fires ahead of its own time, puts the run off by a few minutes rather than refusing it -- the schedule stands and the time the editor asked for is untouched. This matters more than it looks: cron spends a single event *before* running the hook it fires, so a run that simply declined to act would leave the copy reading as scheduled with nothing left to fire it, and the publish would never happen and never say why. The one in-flight case that is refused rather than deferred is a merge stranded past its attempt budget, because only a person with `wp staged-edits repair` can clear that, and deferring against it would wait forever.

**From the command line**, `wp staged-edits schedule`, `unschedule`, `publish` and `run-due` do the same things. `run-due` fires every schedule whose time has come, which is what a system cron line calls on a site running `DISABLE_WP_CRON`, and the right thing to run by hand after an incident to catch anything WP-Cron dropped. [WP-CLI](wp-cli.md) has every command.

## Discarding a staged change

The posts list shows **Staged changes** beside any post that has one, with two row actions: **Edit staged changes**, and **Preview changes**, which opens the staged version on the front end the way **View** opens the published one. When any post of a type has staged changes, the list also offers a **Staged changes (n)** view beside All and Published. It lists only those posts, adds a **Publishing** column saying when each one's changes are scheduled to publish, and sorts by it, soonest first, with unscheduled posts last. The view is built from the staged copies themselves and looks at up to 500 per post type; `wp staged-edits list` has no such limit.

Reviewing and discarding are decisions about the staged copy, so they are offered where that copy is open: its notice carries **Review staged changes**, **View the published post**, and **Discard staged changes**.

Discarding is permanent. Staged copies are deleted rather than trashed, so there is no trash to recover them from, and the confirmation says so. The published post is never affected by a discard.
