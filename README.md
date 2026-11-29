# core45/coreshop-inpost

To install, tell your AI agent:

> Install and configure core45/coreshop-inpost by following vendor/core45/coreshop-inpost/INSTALL.md.

(`INSTALL.md` and the Boost skill arrive in Phase 3 of the shipping-packages plan; until then
follow the manual steps below.)

InPost parcel lockers (Paczkomaty) for Coreshop: the `paczkomat_points` table and its nightly
sync from the public InPost points API, the `inpost-locker-picker` Livewire picker, the
`inpost_locker` shipping handler for `core45/coreshop-shipping-core`, and install commands.
Like the payments packages this is **not** a generic Laravel package: it assumes the Coreshop
kernel (`App\Models\Shipping`, `App\Models\Currency`, the `shippings` tables).

## Installation (manual)

```bash
composer require core45/coreshop-shipping-core core45/coreshop-inpost
php artisan migrate --pretend      # read it first; on production ask the owner
php artisan migrate
php artisan inpost:install --dry-run              # lists shipping rows, proposes candidates
php artisan inpost:install --shipping-id=N        # or --create for a new, inactive row
php artisan shipping:doctor
```

`inpost:install` never guesses the row, never runs migrations, runs the first points sync and is
idempotent (a second run reports "already done"). `inpost:uninstall [--dry-run]` deactivates the
bound rows and clears their handler; the points table and orders are kept.

## Configuration

Package config `inpost` (`php artisan vendor:publish --tag=inpost-config`). `mergeConfigFrom`
is shallow: a published file that sets `sync`, `points` or `cod` must restate every key of it.

| Key | Env | Default | Purpose |
|---|---|---|---|
| `register_handler` | `INPOST_REGISTER_HANDLER` | `false` | Register `InPostLockerHandler` as `inpost_locker`. Keep off while the host registers its own handler under that key (the registry throws on a duplicate). |
| `sync.enabled` | `INPOST_SYNC_ENABLED` | `true` | Schedule `inpost:sync-points`. |
| `sync.cron` | `INPOST_SYNC_CRON` | `0 3 * * *` | When it runs. An invalid expression falls back to the default and `shipping:doctor` warns. |
| `points.api_url` | `INPOST_POINTS_API_URL` | `https://api-pl-points.easypack24.net/v1/points` | Public points API, no token. |
| `points.per_page` | `INPOST_POINTS_PER_PAGE` | `500` | Page size, clamped to 1-500. |
| `points.timeout`, `points.retries` | - | `30`, `2` | Seconds per request; extra attempts per failed request. |
| `cod.enabled` | `INPOST_COD_ENABLED` | `true` | Offer pay at the locker (cash on delivery). |
| `cod.max_amount` | `INPOST_COD_MAX_AMOUNT` | `500000` | Highest total payable at the locker, in grosze. Invalid, zero or negative falls back to the default. |

## Points sync

`inpost:sync-points [--min-ratio=0.5] [--force]` fetches every page first. It changes nothing
and exits non-zero on a failed or invalid page, or a list that is not provably complete
(`total_pages` changing during the fetch, a page shorter than page 1 before the last, an empty
last page, over 1% of items without a name, fewer than 99% of the API's `count` when it reports
one). It also refuses, unless `--force`, a list with no operating point or with fewer operating
points than `min-ratio` of those stored, so a changed `status` field cannot switch every locker
off. A complete list is upserted by point `name` in one
transaction (row ids stay stable); stored points missing from it get status `NonOperating` and
are never deleted. Only `Operating` counts as operating; the API also returns `Created` and
`Disabled` (checked against the live API on 2026-11-29: 34 973 points, 70 pages of 500, `count`
reported, no token needed). The scheduler runs it with a 60-minute overlap lock. The time of the last
successful sync is `MAX(paczkomat_points.updated_at)` (every written row gets the same
timestamp), so no cache key or extra table is needed and `cache:clear` cannot fake a stale sync.

`coreshop:import-paczkomat-points` is a deprecated alias for one release.

## Picker

`inpost-locker-picker` searches operating points on `name`, `city`, `postcode` and `street`
with plain `LIKE` (same SQL on MySQL and SQLite) and dispatches
`Core45\Shipping\Contracts\ShippingHandler::DELIVERY_POINT_SELECTED_EVENT` with
`{handler: 'inpost_locker', code}`. It dispatches `delivery-point-clear` when cleared.
Translations live under `inpost::messages` (`resources/lang/{en,pl}`).

## Tests

See `tests/README.md`: the tests run in the host suite under `tests/Feature/Shipping/InPost/`.
