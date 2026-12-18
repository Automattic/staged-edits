# Staged Edits documentation

New to the plugin? Start with the [README](https://github.com/Automattic/staged-edits/blob/main/README.md), which says what it does and how to install it. These pages cover everything else.

## Concepts

- [Concepts](concepts.md): the words the plugin uses, what happens to a change from staging to publishing, and which parts of a post can be staged.
- [Who stages, and who publishes](who-stages.md): which saves are staged, which are refused and which publish, and what that means for an integration that writes to published posts.

## Using

- [Publishing and discarding](publishing.md): what publishing does, what stops it, what happens when the published post has changed, publishing at a set time, and discarding.
- [For alpha testers](alpha-testers.md): what to expect while testing, and what is and is not guaranteed.

## Extending

- [Actions and filters](hooks.md): every hook the plugin fires, with its arguments, and how to tell a staged copy from an ordinary post.
- [REST API](rest-api.md): what a client is told when a save is staged or refused, the plugin's routes, every error code, and the capabilities each needs.
- [WP-CLI](wp-cli.md): every `wp staged-edits` command and what it prints.

## Site administration

- [Operations](operations.md): stopping staging during an incident, finding and repairing staged copies, what deactivating and deleting the plugin do, and what the plugin stores.
- [VIP Integration Center](vip-integration.md): the manifest, the one runtime config setting, the conformance check, and the handoff to the platform team.
- [Integration Center listing](integration-center.md): the plugin as it is described to VIP customers.

## Upgrading

- [Upgrading](upgrading.md): what changes between releases that a site has to act on.

## Contributing

- [CONTRIBUTING.md](https://github.com/Automattic/staged-edits/blob/main/CONTRIBUTING.md): setting up, the checks to run, and how to send a change.
- [Architecture](architecture.md): what each test suite covers, and where the plugin reaches into the block editor because no API exists yet.
