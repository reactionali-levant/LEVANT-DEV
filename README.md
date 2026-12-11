# LEVANT — internal tools platform

The internal operations platform for a Starlink device estate: one Laravel
application, a React dashboard (Arabic, right-to-left), sideloaded Chrome
extensions (two in use; two retired, disabled and not a working rollback),
three Telegram bots and a transitional Excel integration. Internal
use only — no public sign-up.

**What the system is and how it works: [docs/project/README.md](docs/project/README.md).**
Read it before substantial work.

## Stack

- Laravel 13 on **PHP 8.4** (`ext-imap` for the mail path in production),
  Sanctum, MySQL in production, SQLite in tests
- React 18, Vite 5, TypeScript 5 (strict), plain CSS with design tokens
- Chrome MV3 extensions (`extension/`, `extensions/`)

## Quick start (local)

```bash
composer install
npm ci
cp .env.example .env
php artisan key:generate              # only while APP_KEY is empty
# For a laptop set APP_ENV=local, APP_DEBUG=true and a local database.
# For SQLite set DB_CONNECTION=sqlite and point DB_DATABASE at an absolute
# path (or remove it), then create that file.
php artisan migrate
php artisan db:seed                   # the extension catalog
php artisan platform:make-admin you@company.example
npm run build                         # or: npm run dev
php artisan serve                     # http://127.0.0.1:8000
```

Before running any destructive database command, prove the target is a local
database ([CLAUDE.md](CLAUDE.md) § 9).

## Tests and checks

```bash
composer test                 # the default PHP suite (SQLite in memory, sealed)
composer test:mysql           # the MySQL concurrency suite — truncates its database
npm run build                 # type check + bundle
npm run test:contract         # SPA contract tests
npm run lint
php vendor/bin/phpunit -c phpunit.excel-lab.xml   # ExcelLab (module normally unmounted)
```

## Documentation

| Where | What |
|---|---|
| [docs/project/](docs/project/README.md) | the canonical project documentation: overview, architecture, workflows, operations, decisions |
| [CLAUDE.md](CLAUDE.md) | the engineering and AI operating manual: safety, testing, git and documentation rules |
| [.claude/](.claude/README.md) | rules, skills, commands and review agents for AI-assisted contribution |
| [docs/contracts/](docs/contracts/README.md) | the exact API contracts: each endpoint's shape, refusals and error codes, one document per domain |
| [extension/README.md](extension/README.md) | the unified Chrome extension |
