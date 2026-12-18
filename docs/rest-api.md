# REST API

Part of the [Staged Edits documentation](README.md). New to the plugin? Start with the [README](https://github.com/Automattic/staged-edits/blob/main/README.md).

What a REST client is told when a save is staged or refused, the plugin's own routes, and every error code it returns.

## What a client is told

A staged save is a success, and every client is told so in the shape it understands. Which shape depends on how the request authenticated.

### Machine clients

By default, the first write to a published post by a client authenticated with anything but a cookie (an application password, OAuth, any token client) publishes, as core does: that is the [programmatic first-save seam](who-stages.md#the-programmatic-first-save-seam). When a site has closed the seam with `staged_edits_enforce_programmatic_first_save`, that write is staged instead and returns **200**. The body is the published post's true state, which is to say the change is not in it. What says where the change went is the `staged_edits` field, added to the schema of every post type staging covers:

```json
"staged_edits": {
    "staged": true,
    "staged_copy_id": 456,
    "edit_url": "https://example.com/wp-admin/post.php?post=456&action=edit"
}
```

`staged_edits` is `null` on every response that staged nothing, including a GET of a post that already has a staged copy. It reports what this request did, not what the post holds. `edit_url` is empty when the acting user cannot edit the staged copy.

A write to a post that already has a staged copy never gets this far. It is refused first, on every REST client, with `staged_edits_live_locked` and HTTP 409.

The `staged_edits_staged` 409 below is a different thing and never reached a token client: it is nonce-gated, so only cookie-authenticated editor saves ever met it.

### The block editor

The editor's own protocol is a deliberate route. A save that is going to stage is sent to it instead of the post endpoint:

```
POST /staged-edits/v1/stage/{id}     { title?, content?, excerpt? }
200                           { stagedCopyId, editUrl }
```

A request that carries a field the route knows it cannot stage is refused rather than dropped, with `staged_edits_unstageable_field` and HTTP 400, naming the fields. The route refuses on the parameter being present, whether or not its value differs from the published post's. [Stage a change](#stage-a-change) lists the parameters.

The route stages a first change only. Asked to stage onto a post that already has a copy, it answers `staged_edits_live_locked` with HTTP 409 and does not write, because the request was composed in an editor showing the published words and honoring it would replace what the copy holds rather than add to it.

Underneath that sits the backstop. A cookie-authenticated save that reaches `/wp/v2/{type}/{id}` and would stage is redirected onto the staged copy anyway and answered:

```
409  staged_edits_staged  { staged_copy_id, edit_url }
```

The write succeeded; the staged copy holds the change. The 409 exists because the protocol above is JavaScript, and JavaScript that failed to load must not be the difference between staging and publishing. It fires `staged_edits_staged_via_backstop` when it engages for a save that could have taken the staging route, which is an alarm rather than a report: on a healthy site nothing hears it.

A write that would change a locked field on a staged copy is refused with `staged_edits_field_locked`, HTTP 403, and a `field` key naming the parameter. That code is contract, not an incident identifier: the editor keys its own recovery on it, and integrations may match on it.

`meta` is the one locked field that does not refuse the write. A staged copy's ordinary save often carries `meta` it never asked to stage -- an SEO plugin's own panel, a custom field, core's own footnotes -- and refusing the whole request for it used to cost the title, content, and excerpt sent alongside it. Instead, any key outside the staged-meta set is silently dropped from the request rather than written, the save proceeds with everything else it carried, and the drop is named twice: on the `X-Staged-Edits-Meta-Dropped` response header, a comma-separated list of the keys, and on the [`staged_edits_meta_keys_dropped`](hooks.md#actions) action. The staged-meta set is empty today -- no meta key is staged yet -- so every key currently arrives dropped; a client relying on a meta write to a staged copy should not assume it landed without checking one of those two. That includes core's own footnotes: a footnote added on a staged copy keeps its marker in the content and loses its text, which lives in meta, until the staged-meta set has members. A write refused for some other locked field is refused whole, meta included, and announces nothing about its meta.

`staged_edits_live_locked` is contract in the same way, and will not be renamed:

```
409  staged_edits_live_locked  { live_id, staged_copy_id, edit_url }
```

`edit_url` is the remedy for a person, so a client rendering the refusal can send its reader somewhere without knowing this plugin's routes. `staged_copy_id` is the remedy for a machine, which can read the copy, and publish it through the [merge route](#publish-a-staged-change). Discarding is done from the posts list or the copy's editor notice.

## Routes

The plugin registers three routes under the `staged-edits/v1` namespace. Each takes the post ID in its path.

### Stage a change

```
POST /staged-edits/v1/stage/{id}     { title?, content?, excerpt? }
200                                  { stagedCopyId, editUrl }
```

`{id}` is the published post. `title`, `content` and `excerpt` are optional strings; whatever is sent is written to a new staged copy, and the published post is not touched.

**Who may call it:** a user who can edit the published post (`edit_post`).

A request carrying any of these parameters is refused with `staged_edits_unstageable_field`: `status`, `slug`, `author`, `date`, `date_gmt`, `password`, `featured_media`, `categories`, `tags`, `meta`, `template`, `parent`, `menu_order`, `comment_status`, `ping_status`, `sticky`, `format`. Any other parameter, such as a custom taxonomy's, is ignored.

| Error | Status | When |
| --- | --- | --- |
| `staged_edits_disabled` | 403 | Staging is switched off. |
| `staged_edits_not_published` | 404 | The post does not exist or is not published. |
| `staged_edits_forbidden` | 403 | The user cannot edit the post. |
| `staged_edits_type_not_staged` | 400 | The post's type is not staged. |
| `staged_edits_no_revisions` | 400 | Revisions are off for the post, so a change could not be reviewed. |
| `staged_edits_live_locked` | 409 | The post already has a staged copy. |
| `staged_edits_merge_in_progress` | 409 | A change to the post is being published. |
| `staged_edits_unstageable_field` | 400 | The request carried a field that cannot be staged. |
| `staged_edits_fork_race_unresolved` | 409 | Another request was creating the copy and had not finished. Try again. |
| `staged_edits_staging_failed`, `staged_edits_baseline_failed` | 500 | The copy could not be written. |

### Publish a staged change

```
POST /staged-edits/v1/merge/{id}     { confirm? }
200                                  { liveId, editUrl, viewUrl, revisions }
```

`{id}` is the staged copy. `revisions` is the number of staged revisions adopted into the published post's history. `confirm` is only needed after a `staged_edits_drift` refusal: send back the `live_state` value from that error's data, a 64-character hexadecimal string, to publish over the change it describes.

**Who may call it:** a user who can edit the published post. The check is `edit_post` on the staged copy, which the plugin maps to `edit_post` on the post it stages.

| Error | Status | When |
| --- | --- | --- |
| `staged_edits_disabled` | 403 | Staging is switched off. |
| `staged_edits_not_staged` | 404 | The ID is not a staged copy. Only a user who can edit that post is told so. |
| `staged_edits_forbidden` | 403, or 401 when not logged in | The user cannot publish the copy, or cannot edit the post the ID names. |
| `staged_edits_no_live_post` | 409 | The post the copy stages is gone. |
| `staged_edits_not_published` | 409 | The post the copy stages is no longer published. |
| `staged_edits_merge_in_progress` | 409 | The change is already being published, or an interrupted publish has not been repaired. |
| `staged_edits_drift` | 409 | The published post changed after staging began. The error data carries `live_id`, `drift_kind`, `forked_at`, `live_modified`, `live_state` and `history_url`. |
| `staged_edits_bad_override` | 400 | `confirm` does not match the published post's current state. |
| `staged_edits_merge_vetoed` | 409 | A `staged_edits_pre_merge` filter refused the publish. |

### Schedule a publish

```
POST   /staged-edits/v1/schedule/{id}   { at }
200                                     { scheduledFor, scheduledForLocal, scheduledBy }

DELETE /staged-edits/v1/schedule/{id}
200                                     { scheduled: false }
```

`{id}` is the staged copy. `at` is required and is ISO 8601; a value with no offset is treated as site-local. `scheduledFor` is the time in GMT, `scheduledForLocal` is the same time on the site's clock, and `scheduledBy` is the user ID the publish will run as. Canceling a copy that was not scheduled is not an error.

**Who may call it:** the same users as the publish route.

| Error | Status | When |
| --- | --- | --- |
| `staged_edits_disabled` | 403 | Staging is switched off. |
| `staged_edits_not_staged` | 404 | The ID is not a staged copy. Only a user who can edit that post is told so. |
| `staged_edits_forbidden` | 403, or 401 when not logged in | The user cannot publish the copy, or cannot edit the post the ID names. |
| `staged_edits_no_live_post`, `staged_edits_not_published`, `staged_edits_stranded` | 409 | The copy has no published post to publish to. |
| `staged_edits_merge_in_progress` | 409 | The change is being published. |
| `staged_edits_bad_time` | 400 | `at` is not a date and time the route can read. |
| `staged_edits_time_past` | 400 | `at` is in the past. |
| `staged_edits_cron_failed` | 500 | WordPress could not schedule the event. |

## On core's routes

The plugin also acts on core's own post routes, `/wp/v2/{type}/{id}`, for every post type it stages.

- **The `staged_edits` field** is added to the post's response, in the `view` and `edit` contexts. It is read-only, and `null` except on the response to the request that staged a change. See [Machine clients](#machine-clients).
- **A write to a published post that has a staged copy** is refused with `staged_edits_live_locked`, 409.
- **A cookie-authenticated write that would stage** is staged and answered with `staged_edits_staged`, 409. See [The block editor](#the-block-editor).
- **A write to a staged copy** that changes a locked field is refused with `staged_edits_field_locked`, 403. Meta keys are dropped, and named on the `X-Staged-Edits-Meta-Dropped` response header.
- **A write to either post while the change is being published** is refused with `staged_edits_merge_in_progress`, 409.
- **A staged copy's revisions** (`/wp/v2/{type}/{id}/revisions`) are narrowed to the two that a review compares: the content as published when staging began, and the newest staged save.

The staged status itself, `staged_edits_staged`, is not one a client can set. A write that asks for any status on a staged copy other than trash is refused.

## Capabilities

| Capability | What it decides |
| --- | --- |
| `edit_post` on the published post | Who may stage a change to it, and who may read, edit, review, schedule, publish and discard its staged copy. The plugin maps every read, edit and delete check on a staged copy, and on the copy's revisions, to this. |
| `staged_edits_publish_directly` | Whether a user's ordinary save to a published post publishes without staging. Checked per post, and resolved to the post type's own capability below. |
| `staged_edits_publish_directly_posts`, `staged_edits_publish_directly_pages`, and one per post type | The capability a site grants to a role or a user to let them publish directly. No role holds it by default. On multisite a super admin must be granted it explicitly. |

[Who stages, and who publishes](who-stages.md) explains how these are used.
