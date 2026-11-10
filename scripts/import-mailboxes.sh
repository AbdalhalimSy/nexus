#!/usr/bin/env bash
# Prompt in this terminal and import IMAP mailboxes through artisan.
# Passwords stay on stdin. They are not written to disk and not passed as arguments.
set -euo pipefail
cd "$(dirname "$0")/.."
exec python3 scripts/import_mailboxes.py "$@"
