#!/usr/bin/env bash
set -euo pipefail
gh repo edit engshort/roundcube-mcp \
  --description "MCP server for Roundcube Webmail with scoped OAuth access to email, drafts, attachments, contacts and Sieve filters." \
  --add-topic roundcube --add-topic roundcube-plugin --add-topic mcp \
  --add-topic mcp-server --add-topic model-context-protocol --add-topic email \
  --add-topic webmail --add-topic php --add-topic oauth2 --add-topic imap --add-topic sieve
