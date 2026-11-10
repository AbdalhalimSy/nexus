#!/usr/bin/env python3
"""Prompt for mailbox passwords and import them with artisan.

Passwords are typed into this terminal and sent only on stdin to
`php artisan nexus:import-mailboxes`. They are not written to disk and
not placed in process arguments.

Usage:
  scripts/import-mailboxes.sh --host mail.example.com addresses.txt
  scripts/import-mailboxes.sh --host mail.example.com info@example.com

addresses.txt is one email per line. Blank lines and # comments are ignored.
"""

import getpass
import json
import os
import subprocess
import sys


def ask(label: str) -> str:
    sys.stderr.write(label)
    sys.stderr.flush()
    line = sys.stdin.readline()
    if line == "":
        sys.exit("Could not read from this terminal. Click the terminal panel, run the command again, and type your answer there.")
    return line.strip().lower()


def prompt(label: str) -> str:
    if not os.isatty(sys.stdin.fileno()):
        sys.exit("This terminal is not accepting typed input. Click the terminal panel and run the command again.")
    first = getpass.getpass(label)
    second = getpass.getpass("Confirm: ")
    if first == "" or first != second:
        sys.exit("The passwords did not match, or the password was empty. Nothing was sent.")
    return first


def usage() -> None:
    sys.stderr.write(
        "Usage: scripts/import-mailboxes.sh --host mail.example.com addresses.txt [more@example.com ...]\n"
        "       [--smtp-host HOST] [--imap-port 993] [--smtp-port 465]\n"
        "       [--imap-encryption ssl|starttls] [--smtp-encryption ssl|starttls]\n"
        "       [--from-name NAME] [--php php]\n"
    )


def take(args: list[str], index: int, flag: str) -> str:
    if index >= len(args):
        sys.exit(f"{flag} needs a value.")
    return args[index]


def integer(value: str, flag: str) -> int:
    try:
        return int(value)
    except ValueError:
        sys.exit(f"{flag} must be a number.")


def addresses_from(path: str) -> list[str]:
    found = []
    with open(path, encoding="utf-8") as handle:
        for line in handle:
            line = line.split("#", 1)[0].strip()
            if line:
                found.append(line)
    return found


def main() -> int:
    args = sys.argv[1:]
    host = ""
    smtp_host = ""
    imap_port = 993
    smtp_port = 465
    imap_encryption = "ssl"
    smtp_encryption = "ssl"
    from_name = ""
    php = os.environ.get("NEXUS_PHP", "php")
    emails: list[str] = []

    i = 0
    while i < len(args):
        arg = args[i]
        if arg in ("-h", "--help"):
            usage()
            return 0
        if arg == "--host":
            i += 1
            host = take(args, i, arg)
        elif arg == "--smtp-host":
            i += 1
            smtp_host = take(args, i, arg)
        elif arg == "--imap-port":
            i += 1
            imap_port = integer(take(args, i, arg), arg)
        elif arg == "--smtp-port":
            i += 1
            smtp_port = integer(take(args, i, arg), arg)
        elif arg == "--imap-encryption":
            i += 1
            imap_encryption = take(args, i, arg)
        elif arg == "--smtp-encryption":
            i += 1
            smtp_encryption = take(args, i, arg)
        elif arg == "--from-name":
            i += 1
            from_name = take(args, i, arg)
        elif arg == "--php":
            i += 1
            php = take(args, i, arg)
        elif arg.startswith("-"):
            sys.exit(f"Unknown option {arg}.")
        elif os.path.isfile(arg):
            emails.extend(addresses_from(arg))
        else:
            emails.append(arg)
        i += 1

    if host == "" or not emails:
        usage()
        return 2
    if len(emails) > 20:
        sys.exit("Refusing to import more than 20 mailboxes at once.")

    answer = ask(f"Use one password for all {len(emails)} mailboxes? [y/N] ")
    shared = prompt("Mailbox password: ") if answer in ("y", "yes") else None
    accounts = []
    for email in emails:
        if "@" not in email or " " in email:
            sys.exit(f"Not an email address: {email}")
        local = email.split("@", 1)[0]
        password = shared if shared is not None else prompt(f"Password for {email}: ")
        accounts.append(
            {
                "name": local.replace(".", " ").replace("-", " ").title(),
                "email": email,
                "from_name": from_name,
                "username": email,
                "password": password,
                "imap_host": host,
                "imap_port": imap_port,
                "imap_encryption": imap_encryption,
                "smtp_host": smtp_host or host,
                "smtp_port": smtp_port,
                "smtp_encryption": smtp_encryption,
            }
        )

    completed = subprocess.run(
        [php, "artisan", "nexus:import-mailboxes"],
        input=json.dumps({"accounts": accounts}).encode(),
    )
    return completed.returncode


if __name__ == "__main__":
    raise SystemExit(main())
