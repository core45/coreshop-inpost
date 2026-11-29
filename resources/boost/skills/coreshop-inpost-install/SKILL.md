---
name: coreshop-inpost-install
description: Install and configure core45/coreshop-inpost in a Coreshop shop. Covers the doctor loop, Composer and Boost, migrations, binding the shipping row with inpost:install, the first points sync, ShipX credentials, the webhook URL, queue and schedule, the InPost settings page, and optional InPost Returns.
license: BSD-2-Clause
metadata:
  author: core45
---

# Install core45/coreshop-inpost

The full procedure is `vendor/core45/coreshop-inpost/INSTALL.md`. Read it once, then follow it. This file is the short loop.

## When to activate

- A task installs, repairs or configures InPost lockers, ShipX shipments, the InPost webhook or InPost Returns.
- `php artisan shipping:doctor` fails with an `inpost.*` check id.

## Loop

1. `php artisan shipping:doctor --json | jq -e '.ok and ([.checks[].id | select(startswith("inpost."))] | length > 0)'`. `true` means already installed: stop. Exit 0 of doctor alone does not count (another carrier package can make it pass); when no `inpost.*` id is listed, the package is not installed or not loaded: start at Composer.
2. Take the first failed check with severity `error`. Open the INSTALL.md section its `install_section` names (`core.*` and `host.*` ids: `vendor/core45/coreshop-shipping-core/INSTALL.md`). Do that section only.
3. Run doctor again. Same failed id twice: stop and ask the owner.

Order of a fresh install: Composer (both packages required directly), Boost, Migrations (`migrate --pretend` first, stop on foreign drops), Bind the row (`inpost:install --dry-run`, then `--shipping-id=N` or `--create`), Host adoption, ShipX credentials, Webhook, Queue, InPost settings page, Returns (only with an InPost Returns agreement), Verify.

## Rules

- Never edit `vendor/`. Never run `php artisan migrate` on production without the owner. Never add `--force` to `inpost:install` or `inpost:sync-points` on your own.
- Never guess the shipping row id: read the table that `inpost:install --dry-run` prints, and ask when it is not obvious.
- Never invent, print or log `INPOST_SHIPX_TOKEN`, `INPOST_RETURNS_CLIENT_SECRET` or the webhook secret. Ask the owner; write them to `.env` only.
- `TRUSTED_PROXIES` lists proxy addresses explicitly, never a wildcard.
- Done: `php artisan shipping:doctor` exits 0 and `php artisan test --compact --filter=InPost` is green. Tell the owner the privacy policy must name InPost (and InPost Global when Returns is on).
