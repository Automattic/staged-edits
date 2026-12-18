# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.3.0-alpha.5] - 2026-12-18

A maintenance release. The plugin behaves exactly as 0.3.0-alpha.4 did; its editor script is built with newer tools.

### Maintenance

- Update development dependencies by @dependabot
- Update the pinned GitHub Actions by @dependabot
- Hold TypeScript below its next major version, which the lint rules do not support yet by @ericmann in https://github.com/Automattic/staged-edits/pull/59

## [0.3.0-alpha.4] - 2026-12-18

**Requires WordPress 6.9 or later.** WordPress 6.8 is no longer supported.

The plugin's repository now follows the standards the other WordPress VIP plugins do, and this release carries what a review against them found.

### Added

- Deleting the plugin now removes its stored-state option, pending scheduled publishes and leftover locks, on every site of a network. Staged copies are kept, so installing the plugin again finds them by @ericmann in https://github.com/Automattic/staged-edits/pull/53
- The plugin loads its own translations from `languages/`, and ships a translation template by @ericmann in https://github.com/Automattic/staged-edits/pull/53
- Reference documentation for every action, filter, REST route, error code and WP-CLI command, under `docs/` by @ericmann and @smithjw1 in https://github.com/Automattic/staged-edits/pull/53

### Changed

- The release ZIP is named `staged-edits.zip` and now includes `uninstall.php` and `languages/` by @ericmann in https://github.com/Automattic/staged-edits/pull/53
- The publish and schedule routes answer `staged_edits_forbidden` for any post the caller cannot edit, and 401 when nobody is logged in. Only someone who can edit a post is told it has nothing staged by @ericmann in https://github.com/Automattic/staged-edits/pull/54

### Fixed

- The control that opens the publish-time picker has a name for screen readers, and links that open a new tab say so by @ericmann in https://github.com/Automattic/staged-edits/pull/53
- Opening a staged copy that has been saved many times no longer loads every one of its revisions by @ericmann in https://github.com/Automattic/staged-edits/pull/53

### Security

- A logged-in person's save over REST is staged however their browser sends it by @ericmann in https://github.com/Automattic/staged-edits/pull/54
- The publish and schedule routes give the same answer for every post a caller cannot edit by @ericmann in https://github.com/Automattic/staged-edits/pull/54

### Maintenance

- Adopt the WordPress VIP plugin standards: the standard coding standards ruleset, Composer scripts, test layout, CI workflows, release workflow, Dependabot, and issue and pull request templates by @ericmann in https://github.com/Automattic/staged-edits/pull/53

## [0.3.0-alpha.3] - 2026-12-18

Fixes from the first round of alpha testing.

### Added

- A **Staged changes** view on the posts list, which lists only the posts that have staged changes, with a **Publishing** column saying when each is scheduled to publish, and a **Preview changes** row action by @ericmann in https://github.com/Automattic/staged-edits/pull/48

### Changed

- Multisite super admins now stage like everyone else, unless the `staged_edits_publish_directly_posts` capability is granted to their role or user by @ericmann in https://github.com/Automattic/staged-edits/pull/46
- While a staged change is scheduled, the primary button reads **Publish changes now**, because it still publishes immediately by @ericmann in https://github.com/Automattic/staged-edits/pull/48
- `wp staged-edits list` reports times in the site's timezone with their offset, adds a `last_saved` column, and `staged_by` is now who staged the change, not the post's author. Scripts that parse the old GMT times need updating by @ericmann in https://github.com/Automattic/staged-edits/pull/47
- The `staged_by` value in the `staged_edits_merge_completed` payload is who staged the change, not the post's author by @ericmann in https://github.com/Automattic/staged-edits/pull/46 and https://github.com/Automattic/staged-edits/pull/47

### Fixed

- The lock on a published post that has a staged copy now holds whatever status the write asks for, with revisions or staging switched off, and during an autosave by @ericmann in https://github.com/Automattic/staged-edits/pull/42
- The Site Editor no longer renders blank, and the editor's Summary panel is correct on WordPress 7.2 by @ericmann in https://github.com/Automattic/staged-edits/pull/43
- An interrupted publish can always be finished, and a publish in progress refuses saves, discards and a second publish by @ericmann in https://github.com/Automattic/staged-edits/pull/44
- A post gets one staged copy even when two people save at the same moment, and a new copy no longer reports that the published post has changed by @ericmann in https://github.com/Automattic/staged-edits/pull/45
- A staged copy's revisions can only be read by people who can edit the published post by @ericmann in https://github.com/Automattic/staged-edits/pull/46
- A write WP-CLI refuses now says why, and a classic editor save of a staged copy is saved to the copy and reported correctly by @ericmann in https://github.com/Automattic/staged-edits/pull/47
- The **Stage changes** control looks like a button, and the schedule's date picker works in the site's timezone on WordPress 6.9 by @ericmann in https://github.com/Automattic/staged-edits/pull/48
- While the plugin writes to a staged copy, another plugin's write to a different post no longer passes the lock by @ericmann in https://github.com/Automattic/staged-edits/pull/51

### Maintenance

- Make the end-to-end tests pass on WordPress 7.2 by @ericmann in https://github.com/Automattic/staged-edits/pull/43

## [0.3.0-alpha.2] - 2026-10-23

### Fixed

- `wp help staged-edits` no longer prints an internal reference number after `publish`, `run-due`, `schedule` and `unschedule` by @ericmann in https://github.com/Automattic/staged-edits/pull/17

### Maintenance

- Remove internal references from source comments, tests and the README by @ericmann in https://github.com/Automattic/staged-edits/pull/17

## [0.3.0-alpha.1] - 2026-10-13

**Save without Publish is now Staged Edits.** The plugin's folder and main file have new names, so WordPress treats it as a different plugin: delete Save without Publish, which removes no data, and install Staged Edits. There is no downgrade.

### Changed

- Everything the plugin stored under the `swpub` prefix is renamed on the first request after upgrading: the post status, post meta, scheduled publishes and granted capabilities by @ericmann
- Every `swpub_*` action and filter is now `staged_edits_*`, the REST namespace is `staged-edits/v1`, the response field is `staged_edits`, the command is `wp staged-edits`, and the config constant is `VIP_STAGED_EDITS_CONFIG`. Code written against the old names has to be changed by hand by @ericmann

### Maintenance

- Move the Integration Center manifest to version 2 by @ericmann in https://github.com/Automattic/staged-edits/pull/16

## [0.2.0-alpha.1] - 2026-10-02

The first tagged release, as Save without Publish, and the first the WordPress VIP Integration Center can install.

### Added

- Stage a change to a published post's title, content or excerpt as a private staged copy, review it in WordPress's own revisions view, and publish it to the same post by @ericmann
- Publish a staged change at a set time by @ericmann
- Refuse a publish when the published post changed after staging began, until the person publishing has seen the change by @ericmann
- A runtime config setting, `scheduled_publish_overrides_drift`, for what a scheduled publish does when the published post has changed by @ericmann in https://github.com/Automattic/staged-edits/pull/13

[0.3.0-alpha.5]: https://github.com/Automattic/staged-edits/compare/v0.3.0-alpha.4...v0.3.0-alpha.5
[0.3.0-alpha.4]: https://github.com/Automattic/staged-edits/compare/v0.3.0-alpha.3...v0.3.0-alpha.4
[0.3.0-alpha.3]: https://github.com/Automattic/staged-edits/compare/v0.3.0-alpha.2...v0.3.0-alpha.3
[0.3.0-alpha.2]: https://github.com/Automattic/staged-edits/compare/v0.3.0-alpha.1...v0.3.0-alpha.2
[0.3.0-alpha.1]: https://github.com/Automattic/staged-edits/compare/v0.2.0-alpha.1...v0.3.0-alpha.1
[0.2.0-alpha.1]: https://github.com/Automattic/staged-edits/releases/tag/v0.2.0-alpha.1
