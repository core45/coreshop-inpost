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
| `register_handler` | `INPOST_REGISTER_HANDLER` | `true` | Register `InPostLockerHandler` as `inpost_locker`. Set `false` only to delay the swap while host code still registers its own `inpost_locker` handler (a host registering from `AppServiceProvider::boot()` runs after this package, and the registry throws on its duplicate). A key already taken when the package boots is kept, with a logged warning. |
| `sync.enabled` | `INPOST_SYNC_ENABLED` | `true` | Schedule `inpost:sync-points`. |
| `sync.cron` | `INPOST_SYNC_CRON` | `0 3 * * *` | When it runs. An invalid expression falls back to the default and `shipping:doctor` warns. |
| `points.api_url` | `INPOST_POINTS_API_URL` | `https://api-pl-points.easypack24.net/v1/points` | Public points API, no token. |
| `points.per_page` | `INPOST_POINTS_PER_PAGE` | `500` | Page size, clamped to 1-500. |
| `points.timeout`, `points.retries` | - | `30`, `2` | Seconds per request; extra attempts per failed request. |
| `points.deadline_seconds` | `INPOST_POINTS_DEADLINE_SECONDS` | `1500` | Seconds the whole fetch may take, below the 180-minute overlap lock. |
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

## Shipments (ShipX)

With `INPOST_SHIPX_TOKEN` and `INPOST_SHIPX_ORGANIZATION_ID` set (and `INPOST_REGISTER_HANDLER` not
`false`, so the package handler is the `inpost_locker` handler), `InPostLockerHandler` implements
shipping-core's `CreatesShipments`, `ProvidesBulkLabels` (and `ProvidesLabels`), `TracksShipments`
and `CancelsShipments` through the ShipX API. Without credentials every shipment feature stays off
and `shipping:doctor` only warns.

| Key | Env | Default | Purpose |
|---|---|---|---|
| `shipx.token` | `INPOST_SHIPX_TOKEN` | - | ShipX API token. `.env` only: never in `system_settings` or logs. |
| `shipx.organization_id` | `INPOST_SHIPX_ORGANIZATION_ID` | - | Organization id. |
| `shipx.sandbox` | `INPOST_SHIPX_SANDBOX` | `false` | `sandbox-api-shipx-pl.easypack24.net` instead of `api-shipx-pl.easypack24.net`. |
| `shipx.webhook_secret` | `INPOST_SHIPX_WEBHOOK_SECRET` | - | Secret path token of the webhook URL; empty disables the webhook. |
| `shipx.webhook_cidr` | `INPOST_SHIPX_WEBHOOK_CIDR` | `91.216.25.0/24` | Comma-separated source ranges of InPost webhooks. |
| `shipx.label_format`, `shipx.label_type` | `INPOST_SHIPX_LABEL_FORMAT`, `INPOST_SHIPX_LABEL_TYPE` | `Pdf`, `normal` | Label defaults (`Pdf`/`Zpl`/`Epl`, `normal`/`A6`). |
| `shipx.timeout`, `shipx.connect_timeout` | `INPOST_SHIPX_TIMEOUT`, `INPOST_SHIPX_CONNECT_TIMEOUT` | `20`, `5` | Seconds. |
| `shipx.poll.max_attempts` | `INPOST_SHIPX_POLL_MAX_ATTEMPTS` | `20` | Attempts of the job that waits for `confirmed`. |
| `shipx.refresh.*` | `INPOST_SHIPX_REFRESH_ENABLED`, `INPOST_SHIPX_REFRESH_CRON` | `true`, `15 */2 * * *` | Scheduled `inpost:refresh-shipments` (unfinished shipments younger than 45 days). |
| `shipments.*` | - | see config | Defaults of the InPost settings page. |
| `filament.panel_id`, `filament.navigation_group` | - | `admin`, `null` | Where the InPost pages appear. |

**Settings page** (Filament, added by `InPostPlugin` through `Panel::configureUsing`; needs
`Update:SystemSetting`): per-client values in `system_settings`, each falling back to config:
`inpost.sending_method` (`parcel_locker` | `pop` | `dispatch_order`), `inpost.dropoff_point`,
`inpost.parcel_template`, `inpost.label_format`, `inpost.label_type`, `inpost.insurance_amount` and
`inpost.cod_max_amount` (grosze), `inpost.cod_enabled`, `inpost.sender_*` and `inpost.pickup_*`
(name, company, street, building_number, city, postcode, phone, email), and shipping-core's
`shipping.order_status_sync` (D8). The COD answers of the handler read the settings first, then config.

**Lifecycle.** Create posts `inpost_locker_standard` with the order's receiver (name, email, a
9-digit Polish phone), `parcels.template`, `custom_attributes.target_point`/`sending_method`/
`dropoff_point`, optional insurance, and COD only for an unpaid order whose payment id is in
`coreshop-shipping.payment_rules.on_delivery_payment_ids`, within the limit (insurance is raised to
the COD amount). The call is idempotent per reference: a live ShipX shipment with the same reference
is reused (skipping cancelled ones, ones with every offer unavailable and ids the shop already gave up on),
so a Retry after a lost answer never creates a second parcel; if that lookup fails at all, nothing is posted.
A 4xx on create is stored as Failed with InPost's message; a timeout or 5xx leaves the row claimed with
"outcome unknown". Insurance is offered and sent in PLN only. The parcel size is the
smallest A/B/C that fits the products (`width_mm`, `height_mm`, `depth_mm`, `unit_weight_g`) when the
order travels as one parcel; otherwise the settings default. Over 25 kg is refused before any call.
`PollShipXShipment` (queued, unique per shipment, 15 s doubling to 15 min) waits for `confirmed`
(tracking number) or for every offer being unavailable (Failed, with the reasons in `error`).
Labels exist from `confirmed` on; bulk labels take up to 100 shipments in one call. Cancel is offered
only in `created`/`offers_prepared`. Courier pickups (`dispatch_order`) are ordered on the
"InPost courier pickups" page; the shipments are claimed (pending) under row locks before the call, a lost
answer keeps the claim for 10 minutes, and the InPost pickup number arrives later (Refresh pickup).

**Status map** (`ShipXStatusMap`, from `GET /v1/statuses` on 2026-11-29): `created`/`offers_prepared`/
`offer_selected` → Created, `confirmed` → Confirmed, transport statuses → InTransit, `ready_to_pickup*`
and stored-at-point statuses → ReadyForPickup, `delivered` → Delivered, `returned_to_sender` → Returned,
`canceled` → Cancelled. Exception statuses (`pickup_time_expired`, `avizo`, `undelivered*`,
`rejected_by_receiver`, `oversized`, `claimed`, `missing`, `other`, ...) and unknown ones are kept raw
in `carrier_status` and leave the status unchanged.

**Webhook.** `GET|POST /webhooks/inpost/shipx/{secret}`, outside the `web` group (no session, no CSRF),
rate-limited (120/min per IP). Wrong or unset secret → 404 (`hash_equals`); client IP outside
`webhook_cidr` → 403; GET → 200 for the InPost Manager's URL check. The payload is only a trigger: the
shipment is looked up by its ShipX id (or tracking number) and re-read from the API, and the change goes
through shipping-core's idempotent `applyTracking()`. Unknown shipments answer 200. The IP check uses
`$request->ip()`, so behind a proxy or CDN `TRUSTED_PROXIES` must list the proxy addresses explicitly;
with `'*'` anyone can choose their IP via `X-Forwarded-For` (`shipping:doctor` warns). Paste
`https://<shop>/webhooks/inpost/shipx/<INPOST_SHIPX_WEBHOOK_SECRET>` into the InPost Manager.

**Privacy.** The receiver's name, email and phone are sent to InPost; the shop's privacy policy must name
InPost as a recipient. The ShipX answer is trimmed before it is stored (no receiver data in
`shipments.meta`), and no request, header, body or token is ever logged.

**Not verified against the live API yet** (no sandbox token): the `reference` filter of
`GET /v1/organizations/{org}/shipments`, the bulk label request shape (`POST .../shipments/labels` with
`shipment_ids`), `parcels` as an object, decimal COD/insurance amounts, how an async rejection shows in
`offers[].status = unavailable`, the webhook payload keys (`payload.shipment_id`, `payload.tracking_number`)
and the dispatch order body.
