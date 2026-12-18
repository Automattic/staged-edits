# AGENTS.md

Guidance for coding agents working in this repository.

## What this is

Staged Edits is a WordPress plugin. A change to a published post's title, content or excerpt is saved to a private staged copy, and the published post keeps serving until someone publishes the change. `README.md` describes it, and `docs/README.md` indexes the reference documentation.

The plugin's first duty is containment: nothing may change what readers see without a deliberate act. A change that weakens a refusal, or lets a write reach a published post by a new path, needs a test that proves the published post is unchanged.

## Layout

- `staged-edits.php`: the main plugin file. It registers the hooks and loads nothing else eagerly but `includes/functions.php`.
- `includes/`: PHP, one class per file, named `class-*.php`, in the `StagedEdits` namespace.
- `src/`: the block editor's JavaScript and styles, built into `build/` by `@wordpress/scripts`. `build/` is generated and never committed.
- `modules/entity-fields.js`: a hand-written script module that ships as it is.
- `tests/Unit`, `tests/Integration`, `tests/e2e`: the three test suites. `tests/Fixtures` holds what they share.
- `docs/`: reference documentation. Update it in the same change as the behavior it describes.
- `vip-manifest.yaml`: the WordPress VIP Integration Center manifest.

## Commands

Install with `composer install` and `npm ci`. Build with `npm run build`. Start WordPress with `npx --no wp-env start`.

| Check | Command |
| --- | --- |
| PHP syntax | `composer lint` |
| PHP coding standards | `composer cs` (fix with `composer cs-fix`) |
| JavaScript | `npm run lint:js` |
| Styles | `npm run lint:css` |
| Unit tests | `composer test:unit` |
| Integration tests | `composer test:integration` |
| Integration tests, multisite | `composer test:integration-ms` |
| End-to-end tests | `npm run test:e2e` |
| Integration Center conformance | `npm run validate:integration` |

The integration and end-to-end tests need wp-env running. The end-to-end tests drive `build/`, so build first. To run one integration test: `npx --no wp-env run cli --env-cwd=wp-content/plugins/$(basename "$PWD") ./vendor/bin/phpunit --filter NameOfTest`.

## Conventions

See `CONTRIBUTING.md` for setup, checks and the contribution workflow. Key points:

- **Commits**: Every commit must be signed. Use a [Conventional Commits](https://www.conventionalcommits.org/) prefix (`fix:`, `feat:`, `test:`, `docs:`, `ci:`, `chore:` and so on) with an imperative subject of about 50 characters, and a body that explains why the change was needed rather than what changed. One concern per commit.
- **PRs**: Open against `main`. The title describes the outcome in sentence case, without a conventional commit prefix. The description explains the problem first, then how the PR solves it. PRs land as merge commits, so every commit message reaches `main` as written.
- **Testing**: Write integration tests for WordPress-dependent behavior, unit tests for isolated logic. A bug fix comes with a test that fails without it.
- **Code style**: WordPress coding standards via PHPCS. Tabs for indentation. US English.
- **i18n**: All user-facing strings must use the `staged-edits` text domain.
- **Docs**: A new hook or public function gets a docblock with `@since`, and an entry in the matching page under `docs/`.

## Things that are the way they are on purpose

- `composer test` must run PHPUnit and an end-to-end runner, and the `php` and `wp` lists in `.github/workflows/integration.yml` must stay literal, because the Integration Center checker reads both. See `docs/vip-integration.md`.
- The version appears in `staged-edits.php` (twice), `package.json`, `vip-manifest.yaml` and `README.md`. A test and the release workflow fail if they disagree.
- Do not report a security issue, or describe how one could be exploited, in a public issue, pull request or commit message. See `.github/SECURITY.md`.
