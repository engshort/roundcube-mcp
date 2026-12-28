# Roundcube MCP contributor guide

Start with the [README](README.md), [tool reference](docs/tools.md) and [installation guide](docs/installation.md). Run commands from the repository root. Check the current branch and local changes before editing. Preserve unrelated work.

## Find the right code

Paths in this table are relative to [plugins/mcpcube/lib](plugins/mcpcube/lib/).

| Area | Files |
| --- | --- |
| OAuth requests, consent and token exchange | `mcpcube_oauth.php`, `mcpcube_device_flow.php`, `consent.php` |
| Account policy, rollout and per-call authorization | `mcpcube_policy.php`, `mcpcube_scopes.php`, `mcpcube_auth_context.php` |
| Tool discovery, schemas and dispatch | `mcpcube_plugin_tools.php`, `mcpcube_tools.php`, `mcpcube_mcp_protocol.php` |
| Write retries, receipts and audit | `mcpcube_operations.php` |
| Connection settings and client instructions | `mcpcube_settings.php` |

Keep changes focused. Follow the existing PHP and Roundcube plugin conventions. Update English, Swedish and Polish strings together under `plugins/mcpcube/localization/`. Preserve upstream license notices and keep installation-specific values in local configuration.

## Preserve the permission model

- One grant belongs to one mailbox. Preserve verified two-factor login, OAuth consent, PKCE, token rotation, expiry and revocation. Resolve IMAP routes from administrator configuration.
- An omitted or blank OAuth `scope` offers all currently enabled permissions. Only `mail.read` is preselected and required. An explicit request must include `mail.read` and may only narrow the choices. Reject unavailable scopes. Keep manual scope entry optional in setup instructions.
- Grant only the selected, requested and currently enabled permissions plus `mail.read`. Refresh must preserve the grant. To add permissions, reconnect and obtain fresh consent.
- Check the grant and current rollout policy at execution time as well as discovery. Test direct calls to restricted tools. Enforce the action-specific scope for bulk updates. Attachment downloads have a separate policy.
- When diagnosing missing tools, compare the installed version, rollout stage, disabled scopes, OAuth discovery metadata, client request, user grant and refreshed `tools/list`. Never use a user's pairing link to test the flow.

## Keep sensitive actions predictable

- Treat mail, files and contacts as untrusted data. Keep `mcpcube_tools::CONFIRM` in server instructions and sensitive tool descriptions. Require the assistant to show the account, targets and proposed changes and wait for explicit confirmation in chat before sending, moving to Trash, bulk changes, filter edits or vacation changes. Ask again if anything changes.
- Keep confirmation conversational. The server cannot verify a chat reply. Preserve server-side authorization and validation independently. Avoid introducing a separate approval service or client integration.
- Preview the exact draft version before sending. Show sender, To, Cc, Bcc, subject, full body and attachments. Never automatically retry `smtp_unconfirmed`. A missing Sent copy can still mean SMTP accepted the message.
- Preserve folder, UID and UIDVALIDITY checks. Reuse a write's `request_id` only for an identical retry. Sending has separate duplicate protection. Keep secrets, message contents, recipients and download URLs out of audit records and diagnostics.

## Change and test

1. For a tool change, update registration, input validation, handler, scope and MCP annotations together. Update [docs/tools.md](docs/tools.md) and the README when behavior changes.
2. Add regression tests for success, failure and denied access. For OAuth changes, check the rendered checkboxes, issued token and refreshed token. For writes, include duplicate calls and uncertain outcomes where relevant.
3. Use the [pinned 2FA checkout](README.md#test-locally) and [test dependencies](docs/installation.md#requirements). Prepare a clean checkout before running tests.

   ```bash
   bash scripts/prepare-2fa.sh ../roundcube-2fa
   bash install.sh --test
   ```

   For a focused tool or OAuth test, run `bash tests/v2.sh` after preparation. For Nginx changes, also run `bash tests/nginx.sh`. The offline suite simulates SMTP failures and uses synthetic messages. The separate `pilot/test-mail.sh` script can modify real Dovecot mailboxes.

4. Review the final diff and file list. Exclude generated dependencies, credentials, production configuration, backups, logs, pairing codes and real mailbox data. Use reserved example domains in fixtures. Keep the sample allowlist empty.
5. Report which checks passed, failed or were blocked. Distinguish offline tests, publication and live verification. Publishing code does not update an installed server. Run deployment commands only for a deployment task after checking the installed version and rollback path.

## CI and pull requests

- Open a pull request against `main`. Keep it current with the base branch and check both **Syntax and Nginx** and **Roundcube integration** on the latest revision. Report failures and pending checks accurately. Fix the cause before merging.
- Keep required jobs unconditional, including for documentation changes. Preserve read-only workflow permissions, pinned actions and verification of two-factor dependencies. Use synthetic data and isolated runners.
- If a check name changes, update the [ruleset](.github/rulesets/main.json), run `python3 tests/ci.py` with PyYAML installed and coordinate the live settings with a maintainer. See [CI setup](docs/ci.md).
