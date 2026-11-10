# Contributing

Issues and pull requests are welcome for bug fixes, documentation, and small improvements that keep the single-owner model intact.

## Set up

Follow [docs/LOCAL_SETUP.md](docs/LOCAL_SETUP.md). Tests use a separate MySQL database named `saya_nexus_testing` and never send real mail.

```bash
php artisan test
npm run typecheck
```

PHP changes should pass `vendor/bin/pint --test` for the files you touched.

## Secrets

Do not commit `.env`, mailbox passwords, agent tokens, OAuth client secrets, or production host details. Agent tokens shown by the app are displayed once; a pull request should use placeholders such as `<AGENT_TOKEN>`.

## Security reports

Use [GitHub Security Advisories](https://github.com/AbdalhalimSy/nexus/security/advisories/new) instead of a public issue.
