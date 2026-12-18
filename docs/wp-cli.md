# WP-CLI

Part of the [Staged Edits documentation](README.md). New to the plugin? Start with the [README](https://github.com/Automattic/staged-edits/blob/main/README.md).

Every `wp staged-edits` command, what it needs and what it prints.

A command that fails prints an error and exits with status 1. Commands that publish or schedule act as a person, so they need WP-CLI's own `--user` flag. The messages are in English and are not translated.

## wp staged-edits list

```bash
wp staged-edits list [--format=<format>]
```

Lists every staged copy of every post type, with the post it stages and its state. It has no limit on how many it lists, and it works while staging is switched off.

`--format` is `table` (the default), `csv`, `json` or `yaml`. When there are no staged copies it prints `No staged copies exist.`

| Column | Meaning |
| --- | --- |
| `staged_copy_id` | The staged copy's post ID. |
| `live_id` | The published post's ID. |
| `live_title` | The published post's title. |
| `state` | See below. |
| `phase` | The step an interrupted publish stopped at, if there is one. |
| `attempts` | How many times that publish has been retried. |
| `staged_by` | Who staged the change, which is not necessarily who wrote the post. `(nobody)` when no one was logged in. |
| `staged_at` | When they staged it. It does not move. |
| `last_saved` | The copy's most recent save. |
| `scheduled_for` | When the change is scheduled to publish, if it is. |

Times are in the site's timezone and carry their offset (`2026-12-10 14:57:42 -08:00`), so they agree with what the editor shows and are still unambiguous to a script.

| State | Meaning |
| --- | --- |
| `healthy` | Ready to publish. |
| `drifted` | The published post changed after the change was staged. |
| `live-unpublished` | The post it stages is no longer published. |
| `live-deleted` | The post it stages was deleted. |
| `orphaned` | The copy and its post no longer point at each other. |
| `schedule-refused` | Its last scheduled publish was refused. |
| `merging` | A publish is in progress, or was interrupted and will resume. |
| `merge-stranded` | An interrupted publish has failed too many times to retry on its own. |

## wp staged-edits repair

```bash
wp staged-edits repair <post-id> [--force]
wp staged-edits repair --all [--force]
```

Finishes a publish that was interrupted. `<post-id>` is either post of a pair: the published post or its staged copy. Pass a post ID or `--all`; with neither, it fails with `Pass a post ID, or --all.`

This is not a dry run. Without `--force` it resumes an interrupted publish, clears a pointer to a staged copy that no longer exists, and counts the attempt. A publish that has failed too many times is marked stranded and left alone. `--force` retries a stranded one, once the cause has been addressed.

It prints one line for each post, `<id>: <action> (<reason>)`, and then how many it checked. The action is one of:

| Action | Meaning |
| --- | --- |
| `none` | Nothing was outstanding. An ID that is not a post prints `none (no_post)`. |
| `clear_pointer` | A pointer to a copy that no longer exists was removed. |
| `resume` | An interrupted publish was resumed. |
| `wait` | The publish was retried a moment ago. Run the command again shortly. |
| `stranded` | The publish has failed too many times, or its post can no longer be published to. Use `--force` once the cause is addressed. |
| `surface` | Something needs a person to look at it. |

It needs no `--user`, and it works while staging is switched off.

## wp staged-edits schedule

```bash
wp staged-edits schedule <copy-id> --at=<datetime> --user=<user>
```

Schedules a staged copy to publish at a set time. `--at` is ISO 8601, such as `2027-01-15T09:00:00`; a value with no offset is on the site's clock. Relative phrases such as `+2 minutes` are refused.

`--user` is required and must be able to edit the published post. That person becomes the acting user when the schedule fires, exactly as scheduling from the editor makes the person clicking the acting user.

On success it prints the time in GMT and on the site's clock. It fails with the same errors as the [schedule route](rest-api.md#schedule-a-publish).

## wp staged-edits unschedule

```bash
wp staged-edits unschedule <copy-id>
```

Cancels a staged copy's scheduled publish. It needs no `--user`, and canceling a copy that was not scheduled is not an error.

## wp staged-edits publish

```bash
wp staged-edits publish <copy-id> [--confirm=<token>] --user=<user>
```

Publishes a staged copy now. It is the same publish the editor's **Publish changes** button runs, with the same refusals, as `--user`.

`--confirm` is only needed after the publish was refused because the published post changed. The refusal names a token for the state it saw; pass that token to publish over the change.

On success it prints the published post's ID, the revision that holds its previous content, and how many staged revisions were adopted. It works while staging is switched off, so an operator can clear a copy during an incident.

## wp staged-edits run-due

```bash
wp staged-edits run-due
```

Fires every scheduled publish whose time has come. This is what a system cron line calls on a site running `DISABLE_WP_CRON`, and the right thing to run by hand after an incident to catch anything WP-Cron dropped.

It prints one line for each copy, `<copy-id>: ran`, `refused` or `skipped` with the reason, and then a count of each, or `No schedules are due.`

## A refused write

A WP-CLI command that writes to a post the plugin protects, such as `wp post update` on a published post that has a staged copy, is refused. WordPress reports that as an empty-content error, which names the wrong problem, so the plugin prints a warning of its own ahead of it, naming the post, the staged copy in the way, and the command that publishes it.
