# Contributing to Staged Edits

Thank you for helping. This page covers how to set up, what to run before you open a pull request, and how changes are reviewed and released.

## Code of Conduct

Be kind, assume good intent, and keep discussion about the work. Maintainers may edit or remove comments, commits and issues that do not, and may ask a contributor who persists to stop taking part.

## Getting Started

See [Development](./README.md#development) in the README for the prerequisites and how to start a local WordPress with the plugin loaded.

## Reporting a Security Issue

Please do not open a public issue or pull request for a vulnerability. Report it through [HackerOne](https://hackerone.com/automattic), as the [security policy](./.github/SECURITY.md) describes.

## Making Changes

### Workflow

1. Create a branch from `main`:
   ```bash
   git checkout main
   git pull origin main
   git checkout -b fix/what-this-fixes
   ```

2. Make your changes. PHP lives in `includes/`, the editor's JavaScript and styles in `src/`, and tests in `tests/`. `build/` is generated; do not edit or commit it.

3. Run the checks:
   ```bash
   composer lint
   composer cs
   npm run lint:js
   npm run lint:css
   ```

4. Run the tests:
   ```bash
   composer test:unit
   composer test:integration
   composer test:integration-ms
   npm run test:e2e
   ```

5. Commit your changes, signed, with a [Conventional Commits](https://www.conventionalcommits.org/) prefix and a body that explains why:
   ```bash
   git add path/to/changed-file.php
   git commit -S -m "fix: keep the lock when revisions are off"
   ```

6. Push and open a pull request to `main`.

### Code Standards

- **PHP:** [WordPress Coding Standards](https://github.com/WordPress/WordPress-Coding-Standards) and [WordPress VIP Coding Standards](https://github.com/Automattic/VIP-Coding-Standards), configured in `.phpcs.xml.dist`. Run `composer cs-fix` to fix what can be fixed automatically.
- **JavaScript and styles:** the [@wordpress/scripts](https://www.npmjs.com/package/@wordpress/scripts) lint rules. Run `npm run lint:js -- --fix` and `npm run lint:css -- --fix` to fix what can be fixed automatically.
- **Language:** US English, in code, comments, strings and docs.
- **Strings:** everything a person reads uses the `staged-edits` text domain. A string with a placeholder has a `translators:` comment directly above it.
- **Documentation:** every class, method, function and hook has a docblock. A new hook or public function says which version it arrived in with `@since`. When a change alters what the docs describe, update the page under `docs/` in the same pull request.

### Writing Tests

- New features come with tests. A bug fix comes with a test that fails without the fix: take the fix out, see the test fail, and put it back.
- **Unit tests** go in `tests/Unit` and extend `Yoast\WPTestUtils\BrainMonkey\YoastTestCase`. They run without WordPress, so use them for logic that needs nothing from it.
- **Integration tests** go in `tests/Integration` and extend `StagedEdits\Tests\Integration\TestCase`. They run inside WordPress, in wp-env. Most of this plugin's behavior is a property of how WordPress saves a post, so most of its tests are here.
- **End-to-end tests** go in `tests/e2e` and drive a browser with Playwright. Use them for what only a browser shows: where the editor navigates, what a button says, what a notice links to.
- One class per file, named `*Test.php`. Use `setUp(): void` and `tearDown(): void`.
- Tests must pass in any order. Do not leave a filter, an option, a constant or the current user behind.

[Architecture](./docs/architecture.md) says more about what each suite is for.

### Pull Request Guidelines

- Keep a pull request to one fix or one feature.
- Title it with the outcome, in sentence case, without a Conventional Commits prefix.
- Describe the problem first, then how the pull request solves it. Reference the issue it fixes: `Fixes #123`.
- Every commit must be signed, and must carry a message that explains why the change was needed. Pull requests land as merge commits, so each commit message reaches `main` as written. See [GitHub's guide to signing commits](https://docs.github.com/en/authentication/managing-commit-signature-verification/signing-commits).
- Make sure CI passes before asking for review.

**Important:** do not commit built assets (the `build/` directory). CI builds them, and a check fails a pull request that includes them.

## The VIP Integration Center Check

The plugin ships through the WordPress VIP Integration Center, which has a conformance checker of its own. `npm run validate:integration` runs it against your last commit, and CI runs it on every push. It reads `composer.json`, `vip-manifest.yaml`, the docs and the CI workflows, so a change to any of those can fail it. [VIP Integration Center](./docs/vip-integration.md) explains what it reads and why some things in those files are written the way they are.

## Release Process

Maintainers cut releases from a `release/x.y.z` branch into `main`. The branch updates the version in `staged-edits.php` (the header and the `VERSION` constant), `package.json`, `vip-manifest.yaml` and the `Stable tag` in `README.md`, adds the release to `CHANGELOG.md`, and regenerates `languages/staged-edits.pot` with `composer i18n`.

Pushing the version tag on `main` publishes the GitHub release, with the `CHANGELOG.md` entry as its notes and an installable `staged-edits.zip` attached. A tag with a hyphen in it, such as `v0.3.0-alpha.3`, is published as a pre-release. The release workflow refuses a tag that does not match the version in the plugin header, the README and the manifest.
