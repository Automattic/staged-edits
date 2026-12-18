# Upgrading

Part of the [Staged Edits documentation](README.md). New to the plugin? Start with the [README](https://github.com/Automattic/staged-edits/blob/main/README.md).

What changes between releases that a site has to know about before updating.

## 0.3.0

**Requires WordPress 6.9 or later.** Since 0.3.0-alpha.3 the plugin no longer supports WordPress 6.8.

### The rename from Save without Publish

The plugin was called Save without Publish through 0.2.0-alpha.1, and everything it stored was prefixed `swpub`. The first request after an upgrade renames all of it once, tracked by the `staged_edits_schema` option:

- the `swpub_staged` post status becomes `staged_edits_staged`
- every `_swpub_*` meta key becomes `_staged_edits_*` (and the older `_swpub_shadow_id` pointer becomes `_staged_edits_staged_copy_id`)
- scheduled publishes move from the `swpub_publish_scheduled` cron hook to `staged_edits_publish_scheduled`, at the time they were set for
- `swpub_publish_directly_*` capabilities granted or denied on a role or a user are carried over to `staged_edits_publish_directly_*`

Staged copies created before the rename keep their `swpub-staged-*` slug, which nothing reads. There is no way back: a version from before the rename does not find what this one has renamed.

What a site wrote against the old names is not carried over, and has to be changed by hand: every `swpub_*` action and filter is now `staged_edits_*`, the REST namespace `swpub/v1` is `staged-edits/v1`, the `swpub` response field is `staged_edits`, the `X-SWPub-Meta-Dropped` header is `X-Staged-Edits-Meta-Dropped`, `wp swpub` is `wp staged-edits`, and `VIP_SAVE_WITHOUT_PUBLISH_CONFIG` is `VIP_STAGED_EDITS_CONFIG`.

Staged copies created before drift detection told content changes apart from everything else are backfilled at the same upgrade, from the published post's own row, for every copy whose published post has not been touched since staging began. A copy whose published post already moved is left as it was: drift on it reads `unknown`, exactly as it did before this existed.
