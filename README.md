# Staged Edits

Stable tag: 0.3.0-alpha.5  
Requires at least: 6.9  
Tested up to: 7.2  
Requires PHP: 8.2  
License: GPL-2.0-or-later  
License URI: https://www.gnu.org/licenses/gpl-2.0.html  
Tags: editorial, publishing, workflow, revisions, staging  
Contributors: automattic

Edit a published post as a private staged copy. The live post keeps serving until you publish the change.

<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/assets/readme-banner-dark.svg">
    <img src=".github/assets/readme-banner-light.svg" width="100%" alt="A published post stays live while a private staged copy of it carries the change.">
  </picture>
</p>

<p align="center">
  <a href="https://github.com/Automattic/staged-edits/releases"><img src="https://img.shields.io/github/v/release/Automattic/staged-edits?include_prereleases&sort=semver&label=release&color=96621c" alt="Latest release"></a>
  <a href="https://github.com/Automattic/staged-edits/actions/workflows/integration.yml"><img src="https://github.com/Automattic/staged-edits/actions/workflows/integration.yml/badge.svg?branch=main" alt="Integration tests on main"></a>
  <a href="https://github.com/Automattic/staged-edits/actions/workflows/e2e.yml"><img src="https://github.com/Automattic/staged-edits/actions/workflows/e2e.yml/badge.svg?branch=main" alt="End-to-end tests on main"></a>
  <a href="https://github.com/Automattic/staged-edits/actions/workflows/php-lint.yml"><img src="https://github.com/Automattic/staged-edits/actions/workflows/php-lint.yml/badge.svg?branch=main" alt="Coding standards on main"></a>
  <br>
  <img src="https://img.shields.io/badge/WordPress-6.9%2B-3858e9?logo=wordpress&logoColor=white" alt="Requires WordPress 6.9 or later">
  <img src="https://img.shields.io/badge/PHP-8.2%2B-777bb4?logo=php&logoColor=white" alt="Requires PHP 8.2 or later">
  <a href="https://github.com/Automattic/staged-edits/blob/main/LICENSE"><img src="https://img.shields.io/badge/license-GPL--2.0--or--later-3e6859" alt="License: GPL-2.0-or-later"></a>
</p>

<p align="center">
  <a href="docs/walkthrough/media/staged-edits-walkthrough.mp4"><img src="docs/walkthrough/media/poster-play.jpg" width="720" alt="Watch the walkthrough: Staged Edits in two minutes"></a>
</p>

<p align="center"><em>An edit to a published post in stock WordPress, then the same edit with Staged Edits: review, a refused publish, publishing, scheduling, WP-CLI and discarding. <a href="docs/walkthrough/">How it was made</a>.</em></p>

## Description

Updating a published story shouldn't mean gambling with what readers see.

Staged Edits lets editors revise and review published content without it going live as soon as they hit save. A change to a published post is staged as a private staged copy, and stays staged until someone publishes it deliberately. The published post keeps serving, unchanged, until someone deliberately publishes the change.

What it delivers is that nothing publishes without a deliberate act. It is not an approval workflow: there is no reviewer role, no queue, and no sign-off. Anyone who can edit a staged copy can publish it, and that is on purpose.

Review happens in WordPress's own revisions view, inside the editor, where the change is marked on the blocks that carry it — on WordPress 7.0 and later. Earlier versions review on core's classic compare screen instead, since the in-editor view does not exist yet. Both are core's screens, unmodified: there is no custom diff tool, no editorial dashboard, and no new admin screens.

### How it works

1. A change to a published post is staged: automatically on save for anyone who has not been granted the capability to publish directly, which by default is everyone, or by choosing **Stage changes**.
2. The staged copy is a private post holding the change. The published post keeps serving, and says that staged changes are waiting.
3. Editors keep editing the staged copy. Every save is an ordinary WordPress revision.
4. Anyone who can edit the post reviews the change in WordPress's own revisions view.
5. Publishing applies the staged title, content and excerpt to the published post, adopts the staged revisions into its history, and removes the staged copy.

The published post keeps its ID, URL, publish date, author, comments, terms and featured image throughout. Only the title, content and excerpt can be staged.

### Documentation

The [documentation](https://github.com/Automattic/staged-edits/blob/main/docs/README.md) covers the rest:

- [Concepts](https://github.com/Automattic/staged-edits/blob/main/docs/concepts.md) and [who stages, and who publishes](https://github.com/Automattic/staged-edits/blob/main/docs/who-stages.md)
- [Publishing and discarding](https://github.com/Automattic/staged-edits/blob/main/docs/publishing.md), including publishing at a set time
- [Actions and filters](https://github.com/Automattic/staged-edits/blob/main/docs/hooks.md), the [REST API](https://github.com/Automattic/staged-edits/blob/main/docs/rest-api.md) and [WP-CLI](https://github.com/Automattic/staged-edits/blob/main/docs/wp-cli.md)
- [Operations](https://github.com/Automattic/staged-edits/blob/main/docs/operations.md): the kill switch, repair, and what the plugin stores
- [Upgrading](https://github.com/Automattic/staged-edits/blob/main/docs/upgrading.md)

A site that runs integrations against published content should read [what this means for an integration](https://github.com/Automattic/staged-edits/blob/main/docs/who-stages.md#what-this-means-for-an-integration) before adopting the plugin, not after.

## Installation

### Requirements

- WordPress 6.9 or later. Review is core's in-editor revisions view on 7.0 and later, and core's classic compare screen on 6.9.
- PHP 8.2 or later.
- The block editor.

### Installing

1. Download `staged-edits.zip` from the [latest release](https://github.com/Automattic/staged-edits/releases).
2. In WordPress, go to Plugins, Add New Plugin, Upload Plugin, and upload the ZIP.
3. Activate **Staged Edits**.

There is nothing to configure. From then on, a save to a published post is staged.

The repository itself is not installable as it is: the editor's JavaScript is built, not committed. To run from a checkout, see [Development](#development).

On WordPress VIP the plugin is built to ship through the VIP Integration Center. See [VIP Integration Center](https://github.com/Automattic/staged-edits/blob/main/docs/vip-integration.md).

## Frequently Asked Questions

### Does publishing change the post's URL, date, or comments?

No. Only the title, content, and excerpt change. The published post keeps its ID, so nothing that references it breaks.

### What happens to the staged revision history?

The staged revisions are adopted into the published post's history, so who changed what is preserved. The published post's pre-merge content is written as a revision first and is restorable from the core revision screen.

### We cap revisions. Does this affect that?

Yes, worth knowing. Adopted staged revisions join the published post's history, so a single merge can push a capped post past its cap. WordPress trims oldest-first, so the entries lost are the oldest ones, not the merge. Sites using the default unlimited retention, or a cap in the hundreds, will not notice.

### Is staged content private?

It is excluded from the front end, feeds, sitemaps, search, oEmbed, and the public REST API, and only users who can edit the published post can read it or its revisions.

One exception: **media uploaded while staging is reachable by direct URL**, like all WordPress uploads. Someone who guesses or is given the file URL can open it. Do not treat an unpublished image as embargoed.

### Does staged content appear in an export?

Yes. Staged copies are posts, so a WordPress export or database dump includes them along with their content.

### What happens if I deactivate the plugin?

Existing staged copies remain in the database, but the staged post status is no longer registered, which un-contains them. Discard them, or publish them, before deactivating. During an incident use the `staged_edits_is_enabled` filter instead: it stops staging while keeping existing copies contained.

### What happens if I delete the plugin?

Deleting it removes the plugin's own bookkeeping and leaves every staged copy in the database, so installing it again finds them as they were. [Operations](https://github.com/Automattic/staged-edits/blob/main/docs/operations.md#deactivating-and-deleting-the-plugin) lists exactly what goes and what stays.

### Which edits are staged?

Changes to the title, content, or excerpt of a published post whose type supports revisions and appears in the REST API. Nothing else is ever staged: terms, slug, featured image, author, date, and meta apply to the published post immediately, as core.

**Once a post has a staged copy, every such change is refused**, whatever wrote it. The block editor, the classic editor, WP-CLI, XML-RPC, application passwords, OAuth, another plugin calling `wp_update_post()`, code running as no user at all: all of them are turned away, and neither the published post nor the copy changes. A REST client gets `staged_edits_live_locked` and HTTP 409. Those three fields are edited on the staged copy; everything else on the published post still saves normally.

**Before the post has a copy**, the first save decides. A user holding `staged_edits_publish_directly_posts` publishes, and no role holds it by default; everyone else stages; Quick Edit refuses; a write with nobody logged in publishes; a programmatic write without the capability publishes on the seam and fires an audit event; anything else stages. [Who stages, and who publishes](https://github.com/Automattic/staged-edits/blob/main/docs/who-stages.md) has the whole rule.

### We have an integration that writes to published posts. What happens to it?

While the post it writes to has a staged copy, that write is refused with `staged_edits_live_locked` and HTTP 409, and its content does not reach readers until somebody clears the copy. No filter exempts it, and no capability grant reaches it either. Publish or discard the staged copy; turning staging off with `staged_edits_is_enabled` does not release it. [What this means for an integration](https://github.com/Automattic/staged-edits/blob/main/docs/who-stages.md#what-this-means-for-an-integration) covers the trade.

### Can two people stage changes to the same post?

They share one staged copy. The second editor is told staged changes exist, and by whom, before they save, and is sent to the copy to make their change there rather than on the published post.

If two editors save the same unstaged post in the same moment, one of them creates the copy and the other is refused with `staged_edits_live_locked`, exactly as if they had saved a moment later. Their text stays in their editor; nothing of it is written over the first editor's copy. Creating a copy is serialized per post, so a post never ends up with two.

A save that creates a copy and then cannot write to it — another plugin vetoing the write, say — removes the copy again, so the retry is not refused on behalf of a change that never landed.

### What happens if the published post is unpublished or deleted?

The staged copy is kept, never deleted and never promoted to a published post. It is marked as unable to publish and says why in the editor. If the post is published again, the staged copy can be published as normal, reporting anything that changed while it was away.

### Why can't I stage a category or featured image change?

The review surface is core's revision screen, which only stores title, content, and excerpt. A staged term change could not be reviewed there, and the pre-merge snapshot could not roll it back. Change those on the published post directly, where they take effect immediately.

### Can renaming a staged copy's slug collide with the published post's, the way it does in some other staging tools?

No. The slug is never staged, so there is no second, editable slug to rename into a collision with the first. The staged copy's own screen does not even offer the control: what an editor sees there is the copy's own internal slug (`staged-edits-staged-<id>`), which is never published and never meant to be typed into. To change the URL, open the published post and change it there, the way any other slug change is made.

## Development

### Prerequisites

- [Node.js](https://nodejs.org/) 24 or later
- [Docker Desktop](https://www.docker.com/products/docker-desktop)
- [Composer](https://getcomposer.org/)

### Setup

1. Clone the repository.
2. Install dependencies:
   ~~~bash
   composer install
   npm ci
   ~~~
3. Build the editor's assets:
   ~~~bash
   npm run build
   ~~~
4. Start the WordPress environment:
   ~~~bash
   npx --no wp-env start
   ~~~
5. Open the site at http://localhost:8888
   - Username: `admin`
   - Password: `password`

### Building assets

Run `npm run build` to compile the editor's JavaScript and styles into `build/`, or `npm start` for watch mode. `build/` is not committed.

### Checks

~~~bash
composer lint       # every PHP file parses
composer cs         # PHP coding standards (WordPress and WordPress VIP)
npm run lint:js     # JavaScript
npm run lint:css    # styles
~~~

### Running tests

~~~bash
composer test:unit            # unit tests, no WordPress needed
composer test:integration     # integration tests, in wp-env
composer test:integration-ms  # the same, as a multisite network
npm run test:e2e              # Playwright, against the running wp-env
composer test                 # unit, integration and end-to-end
~~~

The integration and end-to-end tests need the environment started first. The end-to-end tests also need `npx playwright install chromium` once, and `npm run build`, because they drive the built script.

`npm run validate:integration` runs the VIP Integration Center conformance check against the last commit.

## Contributing

Contributions are welcome. [CONTRIBUTING.md](https://github.com/Automattic/staged-edits/blob/main/CONTRIBUTING.md) covers the workflow, the checks to run before opening a pull request, and how releases are made.

## Support

- **Documentation:** [docs](https://github.com/Automattic/staged-edits/blob/main/docs/README.md)
- **Bug reports and feature requests:** [GitHub Issues](https://github.com/Automattic/staged-edits/issues)
- **WordPress VIP customers:** contact VIP Support
- **Security:** please report vulnerabilities through [HackerOne](https://hackerone.com/automattic), not in a public issue

Please use GitHub Issues only for bug reports and feature requests, not general support questions.

## Credits

Staged Edits is built and maintained by [Automattic](https://automattic.com/) for [WordPress VIP](https://wpvip.com/).

## License

Staged Edits is licensed under the GNU General Public License, version 2 or later. See [LICENSE](https://github.com/Automattic/staged-edits/blob/main/LICENSE).

## Changelog

Every change in every release is listed in [CHANGELOG.md](https://github.com/Automattic/staged-edits/blob/main/CHANGELOG.md).
