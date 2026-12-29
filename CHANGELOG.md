# Changelog

## 2.2.0

- Use a passkey after the mailbox password, or switch to Authenticator with one link. Existing Authenticator registrations continue to work.
- Manage passkeys and recovery codes under Settings → Security. Authenticator remains required as a fallback.
- Guide new users through enrollment from OAuth. Approval requires a passkey or Authenticator verification within five minutes. Recovery alone opens webmail only.
- Add schema 3 for passkeys and single-use challenges. Bundle the locked WebAuthn runtime in the signed package. Keep existing grants and support code rollback to 2.1.0.

## 2.1.0

- Add a shell CLI for installation, health checks, configuration, backups, rollback and opt-in scheduled updates.
- Package checksum-verified two-factor dependencies and verify signed GitHub Releases before extraction.
- Support local display names, case-insensitive route overrides and an Apache configuration template.
- Preserve the existing OAuth scope and conversational confirmation model.

## 2.0.0 (source distribution)

- Introduce staged mail, draft, contact and rule operations, operation receipts and auditing.
