# Operations

Part of the [Staged Edits documentation](README.md). New to the plugin? Start with the [README](https://github.com/Automattic/staged-edits/blob/main/README.md).

How to stop staging during an incident, find and repair staged copies, and what deactivating or deleting the plugin does.

## Incident procedure

**To stop staging immediately**, without deactivating the plugin:

```php
add_filter( 'staged_edits_is_enabled', '__return_false' );
```

Saves to a post with no staged copy then behave exactly as core does, and nothing new is staged. Existing staged copies stay registered and contained, and remain visible to the commands below. The posts they stage stay locked: their title, content, and excerpt are still refused on every transport, so the switch cannot put unreviewed work one save away from readers. While it is off, copies cannot be published from the editor, over REST, or by a schedule, which is refused and cleared. `wp staged-edits publish` and `wp staged-edits repair` still work, so an operator can clear a copy from the command line during the incident. Discard a copy from its editor notice to release its post. Deactivating the plugin instead would unregister the staged post status, which un-contains them (see [Deactivating and deleting the plugin](#deactivating-and-deleting-the-plugin)).

**To find staged copies:**

```bash
wp staged-edits list
```

Reports every staged copy of every post type, the post it stages, and its state: `healthy`, `drifted`, `live-unpublished`, `live-deleted`, `orphaned`, `schedule-refused`, `merging`, or `merge-stranded`.

`staged_by` is who staged the change, which is not necessarily who wrote the post. `staged_at` is when they staged it and does not move; `last_saved` is the copy's most recent save. All three times, `scheduled_for` included, are in the site's timezone and carry their offset (`2026-12-10 14:57:42 -08:00`), so they agree with what the editor shows and are still unambiguous to a script.

**To repair an interrupted merge:**

```bash
wp staged-edits repair <post-id>          # finish what was interrupted
wp staged-edits repair <post-id> --force  # retry a merge stranded past its attempt budget
wp staged-edits repair --all
```

Accepts either post of a pair. Without `--force` it is not a dry run: it resumes an interrupted merge, clears a pointer to a copy that no longer exists, and counts the attempt. A merge that fails repeatedly stops re-attempting and is marked stranded, so a failing merge cannot make both posts unopenable; `--force` is how you retry once the cause is addressed. [WP-CLI](wp-cli.md) has every command and what each prints.

## Deactivating and deleting the plugin

**Deactivating** leaves every staged copy in the database, but the staged post status is no longer registered, which un-contains them: WordPress no longer knows to keep them out of sight. Publish or discard every staged copy before deactivating. `wp staged-edits list` names them. During an incident, use the `staged_edits_is_enabled` filter above instead of deactivating.

**Deleting** the plugin from the Plugins screen removes what only means something while the plugin runs:

- the `staged_edits_schema` option, which records the version of the plugin's stored state
- every pending scheduled publish, so none fires with nothing to run it
- any lock left behind by a request that died part-way through

It deliberately leaves every staged copy, and the post meta that ties each copy to its published post. A staged copy is somebody's unpublished work, and deleting a plugin is not a decision to throw that work away. Installing the plugin again finds every copy as it was left, although its schedule has to be set again. To remove the copies too, discard them before deleting the plugin.

On a multisite network, deleting the plugin cleans up every site.

## What the plugin stores

- **Staged copies:** posts with the `staged_edits_staged` status, and their revisions.
- **Post meta**, all of it protected (underscore-prefixed) and none of it exposed over REST. On the published post: `_staged_edits_staged_copy_id`, and `_staged_edits_merge` while a change is being published. On the staged copy: `_staged_edits_live_id`, `_staged_edits_forked_modified_gmt`, `_staged_edits_forked_fingerprint`, `_staged_edits_staged_by`, `_staged_edits_publish_at`, `_staged_edits_publish_scheduled_by`, `_staged_edits_schedule_refused` and `_staged_edits_stranded`.
- **One option:** `staged_edits_schema`, a small autoloaded integer.
- **Cron events:** one single event on the `staged_edits_publish_scheduled` hook for each scheduled publish. There are no recurring events.
- **Locks:** a short-lived lock while a copy is created or published. With a persistent object cache it is a cache entry in the `staged_edits` group. Without one it is an option row, the same lock WordPress core uses for updates, removed when the request ends.

The plugin has no settings screen. Its one setting is read from a constant: see [VIP Integration Center](vip-integration.md#runtime-config).
