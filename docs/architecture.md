# Architecture

Part of the [Staged Edits documentation](README.md). New to the plugin? Start with the [README](https://github.com/Automattic/staged-edits/blob/main/README.md).

For contributors: how the tests are layered, and where the plugin reaches into the block editor because no API exists yet.

## What each test suite covers

There are three suites, and none replaces another.

- **Unit tests** (`tests/Unit`) run without WordPress, in milliseconds. They cover logic that needs nothing from WordPress, such as reading the runtime config.
- **Integration tests** (`tests/Integration`) run inside WordPress, in wp-env. They cover what a browser cannot reach: capability mapping, containment, idempotence, and killing a merge at each phase to prove it resumes.
- **End-to-end tests** (`tests/e2e`) drive a browser with Playwright. They cover the layer where this plugin actually broke during development: an editor that navigates to a different post than it saved, a link whose `href` was empty, a redirect that looped back into its own handler. Every one of those passed PHPUnit.

CI runs the integration tests on PHP 8.2 to 8.5 against WordPress 6.9, 7.0 and 7.2, and on trunk with the latest PHP, as a single site and as a multisite network. It runs the end-to-end tests against WordPress 6.9, 7.2 and trunk. Failed Playwright runs upload their screenshots, traces, and HTML report as a workflow artifact.

## What the editor still has no API for

Several of the editor's surfaces are reached by matching a CSS class or renaming a string, because the block editor offers nothing else. Most have an upstream home already tracked; none of them is work this plugin can do for itself:

- **The primary button's label and action.** There is no filter on `PostPublishButton`, so "Stage changes" (and, once a copy exists, "Save") is applied by matching the button and intercepting the click ([Gutenberg #16308](https://github.com/WordPress/gutenberg/issues/16308) is where that belongs). This one is cosmetic by construction: if the match fails, the editor says so in a notice, the click reaches core, and the server stages the save and steers the editor back into the staging flow. Disabling the button once a copy exists is not part of that surgery: it goes through `lockPostSaving()`, core's own stable switch for it, so it holds even if the label match rots.
- **The title's read-only state.** `PostTitle` has no public read-only prop. Core has one of its own — the title is not editable while a content-only section is being edited — but it is a private selector, and only since WordPress 7.0. Applied by attribute instead, with the same canary as the label above (no upstream issue yet).
- **The date picker's timezone, before WordPress 7.0.** `DateTimePicker` works in the site's timezone from 7.0. On 6.9 it works in the browser's unless it is handed a timezoneless string, so the schedule row always hands it the site's wall-clock time as one. Without that, an editor in a different timezone from the site saw one time and scheduled another.
- **Custom post statuses in the editor.** The editor cannot render one, so the Status row is a plugin panel fill rather than a status the editor understands ([#3144](https://github.com/WordPress/gutenberg/issues/3144), [#66199](https://github.com/WordPress/gutenberg/issues/66199)).
- **Hiding a Summary row on one post.** On WordPress 7.2 and later this has an API, and the plugin uses it: the Summary panel's rows are fields in core's registry, and a script module (`modules/entity-fields.js`, registered by `includes/class-entity-fields.php`) answers `isVisible` per record, so Date, Slug, Author, Template, and Format are not drawn for a staged copy at all. Core's Status row is a group of fields, which that check does not reach, so the module names the status properly, disables its control, and a stylesheet rule hides the row once the plugin's own Status row is on screen. Before 7.2 there is no registry, and the rows are hidden by matching core's class names. Either way a canary discloses a locked row that comes back, including on a Summary panel it does not recognize.
- **A header slot.** There is no registered slot in the editor header, which is why the button above is reached by selector at all. An RFC for one would retire that surgery outright.
