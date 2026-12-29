# Contributing to Roundcube MCP

Start from current main. Read [AGENTS.md](AGENTS.md) for the plugin invariants and run the [offline checks](README.md#test-locally) with the pinned two-factor source. Add success, denial and recovery tests alongside behavioral changes. Use synthetic mail, example domains and disposable keys.

Use a pull request against main. Keep both required CI checks passing. Include the migration and recovery impact, supported platforms and tests performed. Never include a real site's configuration, database, backup, mailbox, credentials, authentication link or logs. Follow the [release checklist](docs/maintenance.md#maintainers) for distribution changes.
