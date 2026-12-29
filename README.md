# Roundcube MCP

[![Release](https://img.shields.io/github/v/release/engshort/roundcube-mcp)](https://github.com/engshort/roundcube-mcp/releases)
[![CI](https://github.com/engshort/roundcube-mcp/actions/workflows/ci.yml/badge.svg)](https://github.com/engshort/roundcube-mcp/actions/workflows/ci.yml)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

MCP server for Roundcube Webmail with scoped OAuth access to email, drafts, attachments, contacts and Sieve filters.

Run the Model Context Protocol server inside Roundcube. A user connects one mailbox, signs in with two-factor authentication and chooses what an assistant can do. The administrator controls which accounts and permissions are available. The example policy starts with an empty allowlist and read-only access.

[Installation](docs/installation.md) · [Tool reference](docs/tools.md) · [CI checks](docs/ci.md) · [License](LICENSE)

## Administrator quick start

On Debian or Ubuntu with Roundcube, MariaDB and Nginx or Apache, follow [Download and verify](docs/maintenance.md#download-and-verify) to verify the public key and start the installer. If you already have the verified release files, run `sudo bash install.sh`.

The [setup wizard](docs/maintenance.md#guided-setup) detects your server and asks for the webmail host, database and first allowed mailbox. From 2.2.1, choose permissions, attachment downloads and optional automatic updates before confirming. Press Enter to keep the safe defaults.

Use the installed CLI for routine maintenance. Run `sudo roundcube-mcp doctor` for full live checks. The final two commands opt into scheduled updates and check their status.

```sh
roundcube-mcp doctor
roundcube-mcp check-update
sudo roundcube-mcp update --dry-run
sudo roundcube-mcp update
sudo roundcube-mcp auto-update enable
roundcube-mcp auto-update status
```

Scheduled updates are off by default. When enabled, they check for compatible stable patch and minor releases daily at 03:00 local time with up to 30 minutes of random delay.

[CLI and recovery](docs/maintenance.md) · [Changelog](CHANGELOG.md) · [Contributing](CONTRIBUTING.md)

## What can I do?

- Find a message by sender and date, read the thread and retrieve a PDF.
- Draft a reply with the account's sender identity and review the exact message before sending.
- Flag messages, file them in folders, restore them from Trash and maintain personal contacts.
- Inspect and edit supported sorting rules or schedule a vacation reply.

The server exposes up to **37 tools across 11 OAuth scopes**. The rollout stage, the user's grant and the attachment policy determine the available tools.

| Stage | Adds | Additional scopes |
| --- | --- | --- |
| 0 | Search, list and read mail, optional attachment downloads | `mail.read` |
| 1 | Threads, filters for search, flags, drafts and replies | `mail.flags`, `mail.drafts` |
| 2 | Folder management, moves, Trash, bulk actions and contacts | `mail.folders`, `mail.move`, `mail.trash`, `contacts.read`, `contacts.write` |
| 3 | Forwarding, draft attachments and sending | `mail.send` |
| 4 | ManageSieve filters and vacation replies | `mail.rules`, `mail.vacation` |

Stages are cumulative. At stage 3, existing `mail.drafts` grants also gain forwarding and attachment editing. Users grant sending separately.

## Sign in with a passkey

Open **Settings → Security**, set up Authenticator and store the four single-use recovery codes somewhere safe. Choose **Add passkey** and name your device. Existing Authenticator users can add a passkey immediately. Roundcube still uses the mailbox password to connect to IMAP.

After entering your password, confirm the passkey prompt or select **Use Authenticator instead**. Browsers without WebAuthn show the six-digit code field. A recovery code opens webmail so you can replace a lost authenticator. Replacing Authenticator removes the old passkeys and generates new recovery codes.

New MCP connections require passkey or Authenticator verification within five minutes of approval. If prompted again, review the permissions before approving. Start a new connection if the ten-minute request expires. Existing connections keep their permissions and expiry.

## Connect a client

After [installing the plugins](docs/installation.md), enable Authenticator in Security or complete setup when prompted during connection. Copy the HTTPS endpoint from Roundcube settings. For Codex, replace the example hostname and run

```sh
codex mcp add mcpcube --url https://webmail.example.test/mcp/abeon
codex mcp login mcpcube
```

Leave the OAuth scopes field blank to choose from all enabled permissions in Roundcube. Only `mail.read` is preselected. If the client requests specific scopes, Roundcube shows only those permissions. For example, `codex mcp login mcpcube --scopes mail.read` limits the connection to reading mail.

Complete the OAuth flow in your browser. Try asking *Which unread messages did I receive this week? Group them by sender.* Reconnect to grant new scopes. Revoke a connection in Roundcube settings when you no longer need it.

**Confirmation happens in chat.** The server instructs the assistant to show the proposed action and wait for an explicit yes before sending, moving to Trash, making bulk changes, editing filters or changing vacation replies. It cannot verify a chat response. A client with a valid write grant can act directly. Give write access only to clients you trust.

## Test locally

The test suite targets a Debian-style Roundcube 1.6 installation. See [dependencies and paths](docs/installation.md#requirements). Run from the repository root with a local checkout of the pinned two-factor plugin.

```sh
git clone https://github.com/alexandregz/twofactor_gauthenticator.git ../roundcube-2fa
git -C ../roundcube-2fa checkout --detach b6afa8f44b1fb005a5a5e3e49e468070899b206a
bash scripts/prepare-2fa.sh ../roundcube-2fa
bash scripts/prepare-webauthn.sh  # Composer 2 on the build host
bash install.sh --test
```

The preparation script verifies the dependency files against [SHA-256 checksums](scripts/2fa.sha256). The offline tests use temporary directories, synthetic messages, simulated mail and contact services, SQLite, an isolated MariaDB bootstrap and the Dovecot Sieve compiler. They include a simulated SMTP failure and an upgrade and rollback rehearsal. Run `bash tests/nginx.sh` separately to check the example Nginx configuration.

This release needs end-to-end testing with your mail services and client before enabling writes. Use isolated accounts and test recipients. Never submit mailbox exports, tokens, private keys or production configuration in issues or pull requests.

## License and credits

Published under the [MIT License](LICENSE). The server builds on [MCPcube](https://github.com/pszweda/mcpcube/tree/27b61b11da3fd0b0510232126b0c2c6ebc7b2449) and includes a modified [twofactor_gauthenticator](https://github.com/alexandregz/twofactor_gauthenticator/tree/b6afa8f44b1fb005a5a5e3e49e468070899b206a). The [MCPcube notice](plugins/mcpcube/LICENSE) and [two-factor plugin notice](plugins/twofactor_gauthenticator/LICENSE) are preserved. External dependencies retain their respective licenses.

**Topics** · roundcube · roundcube-plugin · mcp · mcp-server · model-context-protocol · email · webmail · php · oauth2 · imap · sieve
