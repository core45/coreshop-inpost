# core45/coreshop-inpost

To install, run `composer require core45/coreshop-shipping-core core45/coreshop-inpost`, then tell your AI agent:

> Install and configure core45/coreshop-inpost by following vendor/core45/coreshop-inpost/INSTALL.md.

Once the shop has the one-time shipping rule (`vendor/core45/coreshop-shipping-core/INSTALL.md`), the shorter
"Install and configure core45/coreshop-inpost" also works. The manual steps are below.

InPost parcel lockers (Paczkomaty) for Coreshop: the `paczkomat_points` table and its nightly
sync from the public InPost points API, the `inpost-locker-picker` Livewire picker, the
`inpost_locker` shipping handler for `core45/coreshop-shipping-core`, and install commands.
Like the payments packages this is **not** a generic Laravel package: it assumes the Coreshop
kernel (`App\Models\Shipping`, `App\Models\Currency`, the `shippings` tables).

## Owner checklist

The steps a shop owner does by hand, in order. The agent steps are in `INSTALL.md`.

1. **Migrate.** Run `php artisan migrate --pretend` first and read it: `migrate` runs every pending migration of the shop, not only these. Then run `php artisan migrate`.
2. **Load the lockers.** `inpost:install` runs the first points sync. If the shop bound its locker row with its own migration instead, `inpost:install` never ran and the list is empty: run `php artisan inpost:sync-points` once (about 35 000 points, roughly one minute). After that the scheduler syncs every night (`INPOST_SYNC_CRON`, default 03:00). The scheduler needs `php artisan schedule:run` every minute in cron.
3. **ShipX credentials** (only for parcels, labels, tracking and courier pickups; lockers at checkout work without them). In the InPost Manager, Moje konto > API:
   - generate a ShipX API token and put it in `.env` as `INPOST_SHIPX_TOKEN`;
   - copy the organization id into `INPOST_SHIPX_ORGANIZATION_ID`;
   - `INPOST_SHIPX_SANDBOX=true` only for a sandbox token, `false` for a production token. Smoke-test with the sandbox before going live (see "Not verified against the live API yet" below).
4. **Old key.** A shop that used the old `patryk-sawicki/inpost-laravel` SDK may still have `INPOST_API_KEY` in `.env`. This package does not read it. Delete the line. If that token was ever committed to git (for example in an `.env` backup), it is leaked: generate a new token in the InPost Manager and use the new one in `INPOST_SHIPX_TOKEN`.
5. **Webhook.** Set `INPOST_SHIPX_WEBHOOK_SECRET` to a random string of 16 to 200 letters, digits, `-` or `_` (for example `openssl rand -hex 32`). `php artisan shipping:doctor` then prints the webhook URL; paste it into the InPost Manager (Moje konto > API > Webhook).
6. **Production server.** A real queue worker (not `QUEUE_CONNECTION=sync`); `TRUSTED_PROXIES` listing your proxies explicitly, never `*`; `php artisan config:clear` after every `.env` change if config is cached.
7. **InPost Returns** (optional, per shop). Ask the InPost Integration Team for Returns API credentials and set `INPOST_RETURNS_CLIENT_ID`, `INPOST_RETURNS_CLIENT_SECRET` and `INPOST_RETURNS_ORGANIZATION_ID`. Leave all three empty to keep Returns off.
8. **Privacy policy.** Name InPost (and, with Returns, InPost Global) as recipients of the customer's name, phone and e-mail.
9. **Check.** `php artisan shipping:doctor` must end with `0 errors` and exit 0. Warnings name what is still optional or missing, and the `INSTALL.md` section that fixes it.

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
| `cod.enabled` | `INPOST_COD_ENABLED` | `true` | Offer pay at the locker (cash on delivery). The settings page overrides it. |
| `cod.max_amount` | `INPOST_COD_MAX_AMOUNT` | `500000` | Highest total payable at the locker, in grosze (5 000 PLN; the default comes from a third-party page, so check it against your InPost contract). Invalid, zero or negative falls back to the default. Only PLN has a limit: in another charge currency pay at the locker is not offered. |

Pay at the locker also needs the shop's payment rule in `config/coreshop-shipping.php` (shipping-core): `payment_rules.on_delivery_payment_ids` lists the on-delivery payment method ids and `payment_rules.on_delivery_by_handler` maps a handler key to one of them, for example `['_no_handler' => <courier cash on delivery id>, 'inpost_locker' => <pay at the locker id>]`. Use the ids of the shop's own payment methods table; never copy an id from another shop. With these rules the locker id is offered only for a locker line that is the bulk line (or a cart whose physical separate lines are all lockers), while the handler supports COD (`cod.enabled` or the settings page) and the charge is at or below the limit; courier cash on delivery is not offered for a locker. `shipping:doctor` (`core.payment_rules`) checks the shape; see the "Payment rules" section of `vendor/core45/coreshop-shipping-core/INSTALL.md`. A shop that uses the locker payment method of `core45/coreshop-offline-payments` can switch it off with `OFFLINE_PACZKOMAT_ENABLED=false`: the locker id then drops out of the offered methods and the customer pays online.

## Points sync

`inpost:sync-points [--min-ratio=0.9] [--force]` fetches every page first. It changes nothing
and exits non-zero on a failed or invalid page, or a list that is not provably complete
(`total_pages` changing during the fetch, a page shorter than page 1 before the last, an empty
last page, over 1% of items without a name, fewer than 99% of the API's `count` when it reports
one). It also refuses, unless `--force`, a list with no operating point or with fewer operating
points than `min-ratio` of those stored, so a changed `status` field cannot switch every locker
off. A complete list is upserted by point `name` in one
transaction (row ids stay stable); stored points missing from it get status `NonOperating` and
are never deleted. Only `Operating` counts as operating; the API also returns `Created` and
`Disabled` (checked against the live API on 2026-11-29: 34 973 points, 70 pages of 500, `count`
reported, no token needed). The sync also fills the plain columns `city`, `postcode` and `street` that the picker searches. The scheduler runs it with `withoutOverlapping` (a 180-minute lock that expires, so a crashed run never blocks the next) and `onOneServer`, which needs a cache store shared by all servers. The time of the last
successful sync is `MAX(paczkomat_points.updated_at)` (every written row gets the same
timestamp), so no cache key or extra table is needed and `cache:clear` cannot fake a stale sync.

`coreshop:import-paczkomat-points` is a deprecated alias for one release.

## Picker

`inpost-locker-picker` searches operating points on `name`, `city`, `postcode` and `street`
with plain `LIKE` (same SQL on MySQL and SQLite) and dispatches
`Core45\Shipping\Contracts\ShippingHandler::DELIVERY_POINT_SELECTED_EVENT` with
`{handler: 'inpost_locker', code}`. It dispatches `delivery-point-clear` when cleared.
Translations live under `inpost::messages` (`resources/lang/{en,pl}`). The host mounts the component named by `InPostLockerHandler::pickerComponent()`, never a hardcoded one (`inpost.host_picker_leftover` in `shipping:doctor` flags the old host component). The list shows each locker's name, address and location description; lockers are not configured in the admin, the list refreshes by itself with the nightly sync. Only operating lockers are found. The checkout session keeps only `{handler, code}` of the choice (never a resolved point), so the host re-resolves it through the registry on every read and refuses a locker that became non-operating after it was picked.

## Orders and checkout

- The order keeps `shipping_id` of the bound row (any id). `orders.data['delivery_point']` is shipping-core's `DeliveryPoint` snapshot (`handler`, `code`, label, address lines, city, postcode, country); it never changes after the order exists, so later point changes never alter an order.
- A **bulk** locker line makes the locker the order's shipping address, so the address fields are hidden for it and a locker-only order stores the locker address. A **separate** locker line keeps the customer address on the order and records the locker on that line.
- Legacy keys are still written for old readers: `data['paczkomat']['delivery_point']` (through `ProvidesLegacyOrderData`) and `data['delivery_points'][cartKey]` for separate lines. New readers use `data['delivery_point']`.
- Payment: online methods are always offered; pay at the locker only within the COD limit (see Configuration). A locker-only cart keeps the payment selector hidden until a locker is chosen, and a cart with nothing physical gets no pay-on-delivery method.
- The URL prefix `/inpost` belongs to this package (the signed return label link). The host must not route its own pages there, and its redirect rules and 404 log must treat it as reserved.

## Returns (InPost Returns API, optional per client)

On only while `INPOST_RETURNS_CLIENT_ID`, `INPOST_RETURNS_CLIENT_SECRET` and
`INPOST_RETURNS_ORGANIZATION_ID` (the Returns organization UUID, not the ShipX id) are set; otherwise
the Create return action stays hidden and `shipping:doctor` reports `inpost.returns_not_configured`
as passed. `INPOST_RETURNS_SANDBOX=true` uses `https://stage-api.inpost-group.com`.
`INPOST_RETURNS_DROP_OFF_CODE` (default true) picks a drop-off code for a parcel locker or a printable
label; `INPOST_RETURNS_EXPIRATION_DAYS` (default 14, from 7 to 60) sets the expiry. `INPOST_RETURNS_CLIENT_PREFIX`
(optional) is the per-shop prefix of the return reference; empty uses the slug of `APP_NAME`. `INPOST_RETURNS_TIMEOUT` (default `20`) and `INPOST_RETURNS_CONNECT_TIMEOUT` (default `5`) are the seconds per Returns request and to connect.

- **Client** (`Returns\ReturnsClient`): OAuth2 `client_credentials` (Basic auth, scopes
  `api:returns:read api:returns:write`); the token is cached encrypted until 60 s before `expires_in`; a
  401 drops it and repeats the call once. Every call has its own `X-Request-ID`; nothing is logged.
- **Create return** is offered for a delivered or ready-for-pickup outbound InPost shipment without an
  open return. The customer is the sender (order email, phone in E.164: a "(0)" trunk prefix after the country code is dropped, and a 9-digit number gets `+48`
  only for an order from Poland), `references.orderNumber` is the order number and `references.clientId`
  is `<prefix>-<row id>` (prefix: `INPOST_RETURNS_CLIENT_PREFIX`, else the slug of `APP_NAME`), so several shops
  on one InPost account never share a reference.
  A refusal (4xx), missing customer data or a failed token request marks the return Failed (Create return
  is offered again); a timeout or 5xx keeps it open with the outcome unknown, and Retry on the return row
  opens after 10 minutes. The Returns API reads a return by its id but cannot find one by reference, so
  Retry of a return of unknown outcome first asks the admin to tick "I checked the InPost Returns panel and there
  is no return for this order" (the dialog names the `clientId` and order number to look for). A return found in
  the panel is linked with the row action **Enter existing return id** (read with a GET, never POSTed again; it
  shares Retry's 10 minute window, so one in flight closes the other). A return that InPost accepted but whose
  201 had no drop-off code or tracking number is looked up once by id; `inpost:refresh-shipments` completes it later.
- **Expiry**: a registered return still Created after its expiry no longer blocks a new return, and the daily
  `shipping:expire-returns` (04:40) sets it to Cancelled locally (a local event and a note; nothing is sent to InPost).
- **Customer mail** (`ReturnCreatedNotification`, queued, en/pl): the drop-off code, or a temporary signed
  link to `GET /inpost/returns/{shipment}/label` (valid until the return expires, at most 60 days;
  `no-store`; always `application/pdf`; unsigned or expired → 403; a validly signed link that cannot be served,
  e.g. the return is cancelled or failed, has no tracking number yet or Returns is off → 410), plus the tracking
  number and expiry. While the return has neither a code nor a tracking number the mail is held (a note on the row)
  and sent once `inpost:refresh-shipments` finds one; the "mailed" flag is set only after the mail is queued. InPost's own
  `labelUrl` is never stored or mailed.
- **Tracking**: returns are tracked by tracking number through the public ShipX tracking endpoint (no
  token needed), on Refresh and in `inpost:refresh-shipments`, which also completes returns that lack a code or
  tracking number and mails the customer. They never change the order status, and
  cannot be cancelled or picked up.
- **Privacy**: the customer's name, email and phone go to InPost (`api.inpost-group.com`).
- **For developers**: `InPostReturns` creates the return through shipping-core's `CreatesReturns` capability. A refusal is Failed, anything else is outcome unknown, Retry runs on the claimed row, `ReturnResult` may carry `expiresAt` (stored as `meta.return_expires_at`), and no label URL that carries a token is stored.

**Not verified against the live API yet** (no Returns credentials): the token request, the create payload
as sent, `dropOffCode`/`trackingNumber` in the 201 itself, the label `Accept` value and whether drop-off
code returns have a label, and whether ShipX tracking knows parcels created through the Returns API.

## Tests

See `tests/README.md`: the tests live in `tests/Feature/`. Standalone, `composer install` then
`vendor/bin/pest` and `vendor/bin/phpstan analyse` (PHP 8.4 and 8.5; there is no hosted CI, so run
them locally before a release); inside the Coreshop host they run in the host suite (`php artisan test --compact vendor/core45/coreshop-inpost/tests` when the tests are present in the vendor copy; in the Coreshop monorepo `packages/coreshop-inpost/tests`). The host's `phpunit.xml` should blank `INPOST_SHIPX_TOKEN`, `INPOST_SHIPX_ORGANIZATION_ID`, `INPOST_SHIPX_WEBHOOK_SECRET` and the three `INPOST_RETURNS_*` credentials, so a test never uses real keys.

## Shipments (ShipX)

With `INPOST_SHIPX_TOKEN` and `INPOST_SHIPX_ORGANIZATION_ID` set (and `INPOST_REGISTER_HANDLER` not
`false`, so the package handler is the `inpost_locker` handler), `InPostLockerHandler` implements
shipping-core's `CreatesShipments`, `ProvidesBulkLabels` (and `ProvidesLabels`), `TracksShipments`,
`CancelsShipments` and `OrdersPickups` (dispatch orders) through the ShipX API. The polls and webhook
re-reads are queued jobs: run a queue worker (`QUEUE_CONNECTION` other than `sync`, which
`shipping:doctor` warns about). Without credentials every shipment feature stays off
and `shipping:doctor` only warns.

| Key | Env | Default | Purpose |
|---|---|---|---|
| `shipx.token` | `INPOST_SHIPX_TOKEN` | - | ShipX API token. `.env` only: never in `system_settings` or logs. |
| `shipx.organization_id` | `INPOST_SHIPX_ORGANIZATION_ID` | - | Organization id. |
| `shipx.sandbox` | `INPOST_SHIPX_SANDBOX` | `false` | `sandbox-api-shipx-pl.easypack24.net` instead of `api-shipx-pl.easypack24.net`. |
| `shipx.webhook_secret` | `INPOST_SHIPX_WEBHOOK_SECRET` | - | Secret path token of the webhook URL, 16 to 200 letters, digits, `-` or `_`; empty (or any other value) disables the webhook. |
| `shipx.webhook_cidr` | `INPOST_SHIPX_WEBHOOK_CIDR` | `91.216.25.0/24` | Comma-separated source ranges of InPost webhooks. |
| `shipx.label_format`, `shipx.label_type` | `INPOST_SHIPX_LABEL_FORMAT`, `INPOST_SHIPX_LABEL_TYPE` | `Pdf`, `normal` | Label defaults (`Pdf`/`Zpl`/`Epl`, `normal`/`A6`). |
| `shipx.tracking_url` | `INPOST_SHIPX_TRACKING_URL` | InPost tracking page (`https://inpost.pl/sledzenie-przesylek?number=:number`) | Customer tracking link; `:number` is the tracking number. |
| `shipments.sending_method` | `INPOST_SHIPX_SENDING_METHOD` | `parcel_locker` | Default sending method (`parcel_locker`, `pop`, `dispatch_order`) until the settings page is saved. |
| `shipx.timeout`, `shipx.connect_timeout` | `INPOST_SHIPX_TIMEOUT`, `INPOST_SHIPX_CONNECT_TIMEOUT` | `20`, `5` | Seconds. |
| `shipx.poll.max_attempts` | `INPOST_SHIPX_POLL_MAX_ATTEMPTS` | `20` | Attempts of the job that waits for `confirmed`. |
| `shipx.refresh.*` | `INPOST_SHIPX_REFRESH_ENABLED`, `INPOST_SHIPX_REFRESH_CRON` | `true`, `15 */2 * * *` | Scheduled `inpost:refresh-shipments` (unfinished shipments created or with an event in the last 45 days; it reports how many it skipped). |
| `shipments.*` | - | see config | Defaults of the InPost settings page. |
| `filament.panel_id`, `filament.navigation_group` | - | `admin`, `null` | Where the InPost pages appear. |

**Settings page** (Filament, added by `InPostPlugin` through `Panel::configureUsing`; slug `inpost-settings`, needs
the `update` ability on the host's `SystemSetting` model, through the host's policy; in a Filament Shield shop typically `Update:SystemSetting`): per-client values in `system_settings` under `inpost.*`, each falling back to config. The API token is never on the page (`.env` only):
`inpost.sending_method` (`parcel_locker` | `pop` | `dispatch_order`), `inpost.dropoff_point`,
`inpost.parcel_template`, `inpost.label_format`, `inpost.label_type`, `inpost.insurance_amount` and
`inpost.cod_max_amount` (grosze), `inpost.cod_enabled`, `inpost.sender_*` and `inpost.pickup_*`
(name, company, street, building_number, city, postcode, phone, email), and shipping-core's
`shipping.order_status_sync` . The COD answers of the handler read the settings first, then config.
Each field's hint shows "Default" or "Set on this page", and the subheading explains the rule. Only values that differ from the config default are stored; an emptied field, or one set back to its
default, removes the row, so a later `.env` change still applies. The COD limit is required only while
COD is on.

**Lifecycle.** Create posts `inpost_locker_standard` with the order's receiver (name, email, a
9-digit Polish phone), `parcels.template`, `custom_attributes.target_point`/`sending_method`/
`dropoff_point`, optional insurance, and COD only for an unpaid order whose payment id is
`coreshop-shipping.payment_rules.on_delivery_by_handler['inpost_locker']` (pay at the locker), within the
limit (insurance is raised to the COD amount). The call is idempotent per reference (cut to 100
characters once): a live ShipX shipment with the same reference is reused (skipping cancelled ones, ones
with every offer unavailable and ids the shop already gave up on, including a retried row's
`meta['previous_external_ids']`), so a Retry after a lost answer never creates a second parcel; if that
lookup fails at all, nothing is posted. A hit whose target point, parcel size, COD or insurance differs
is refused with an error naming it; nothing is posted. The Failed row keeps the id in `meta['conflicting_external_id']` and offers two actions: "Adopt InPost shipment :id" (re-reads it with `GET /v1/shipments/{id}`, refuses cancelled, rejected or other-reference ones, then takes over its point, size and amounts) and "Ignore shipment :id" (Retry then creates a new parcel); both need the `update` ability on the shipment (shipping-core's actions call `can('update', $shipment)`; its `ShipmentPolicy`, registered for `Shipment`, delegates to the host's Order policy `update` ability, in a Filament Shield shop typically `Update:Order`). Cancelling it in the InPost Manager, then Retry, also works.
A reference listing that is malformed, or incomplete (more entries announced than returned within 10 pages of 100), keeps "outcome unknown" and never creates a parcel. COD is sent only for a line that collects on delivery and only up to what the order's other active parcels leave of the order total (see the shipping-core README).
A 4xx on create is stored as Failed with InPost's message; a timeout or 5xx leaves the row claimed with
"outcome unknown". Insurance is offered and sent in PLN only. The parcel size is the
smallest A/B/C that fits the products (`width_mm`, `height_mm`, `depth_mm`, `unit_weight_g`) when the
order travels as one parcel; otherwise the settings default. Over 25 kg is refused before any call (known only while the order travels as one parcel).
`PollShipXShipment` (queued, unique per shipment, 15 s doubling to 15 min, not dispatched on the sync
queue) waits for `confirmed` (tracking number) or for every offer being unavailable (Failed through
`ShipmentService::markFailed()`, with the reasons in `error`). A tracking 404 reads the shipment
endpoint instead only for a Confirmed parcel with no tracking history yet. A cancel answered 404 is confirmed with
`GET /v1/shipments/{id}`: a second 404 or status `canceled` cancels the row; a live shipment or a failed GET refuses
with a clear error and changes nothing.
Labels exist from `confirmed` on; bulk labels take up to 100 shipments in one call. Cancel is offered
only in `created`/`offers_prepared`. Courier pickups (`dispatch_order`) are ordered on the
"InPost courier pickups" page; the shipments are claimed (pending) under row locks, in id order, before the call. A lost
answer keeps the claim until an admin checks the InPost Manager and uses "I checked the InPost Manager"
(offered once the call has certainly ended: older than the ShipX request and connection timeouts plus a minute, about 85 seconds with the defaults); the InPost pickup number arrives later (Refresh pickup).

**Where the admin finds it.** The order's Shipments tab (relation manager) offers only the actions the carrier supports: Create shipment, Download label, Refresh status, Cancel, Create return. A failed row can be retried; a row whose outcome is unknown opens Retry 10 minutes after the error. The orders table has a bulk action **Print labels** (up to 100 shipments per call). The `note` column shows in grey under the status badge; the Error column is for failures only. `shipments.order_id` is nullable: a force-deleted order leaves its shipments as an audit trail (no longer on any order page, label download refused), and a soft-deleted order cancels nothing at the carrier. Cash on delivery across several parcels is split per line by shipping-core (see its README).

**Status map** (`ShipXStatusMap`, from `GET /v1/statuses` on 2026-11-29): `created`/`offers_prepared`/
`offer_selected` → Created, `confirmed` → Confirmed, transport statuses → InTransit, `ready_to_pickup*`
and stored-at-point statuses → ReadyForPickup, `delivered` → Delivered, `returned_to_sender` → Returned,
`canceled` → Cancelled. Exception statuses (`pickup_time_expired`, `avizo`, `undelivered*`,
`rejected_by_receiver`, `oversized`, `claimed`, `missing`, `other`, ...) and unknown ones are kept raw
in `carrier_status` and leave the status unchanged.

**Webhook.** `GET|POST /webhooks/inpost/shipx/{secret}`, outside the `web` group (no session, no CSRF),
rate-limited (120/min per IP). Wrong or unset secret → 404 (`hash_equals`); client IP outside
`webhook_cidr` → 403; GET → 200 for the InPost Manager's URL check. The payload is only a trigger: the
shipment is looked up by its ShipX id (or tracking number) and re-read from the API by a queued
`RefreshShipXShipment` job (unique per shipment until it starts), and the change goes through
shipping-core's idempotent `applyTracking()`. Unknown shipments, and any failure while handling the call,
answer 200 (logged). The refresh job retries with backoff when ShipX is unreachable, times out or answers 5xx (`ShipmentOperationFailed::$transient`); a 4xx or the last attempt is logged and dropped. The IP check uses `$request->ip()` (an IPv4-mapped IPv6 address counts as IPv4), so
behind a proxy or CDN `TRUSTED_PROXIES` must list the proxy addresses explicitly; a trust-any-peer value
(`*`, `**`, `REMOTE_ADDR`, `0.0.0.0/0`, `::/0`) lets a client choose its IP via `X-Forwarded-For`
(`shipping:doctor`: an error while the webhook is on). The package itself does not configure any 404 log or Telescope. Host requirement: keep `/inpost` URLs and webhook URLs (`/webhooks/...`) out of the host's 404 log and Telescope, and store other logged 404 URLs without the query string, because signed label links and webhook URLs carry secrets. Paste
`https://<shop>/webhooks/inpost/shipx/<INPOST_SHIPX_WEBHOOK_SECRET>` into the InPost Manager.

**Privacy.** The receiver's name, email and phone are sent to InPost; the shop's privacy policy must name
InPost as a recipient. The ShipX answer is trimmed before it is stored (no receiver data in
`shipments.meta`), and no request, header, body or token is ever logged.

**Not verified against the live API yet** (no sandbox token): the `reference` filter of
`GET /v1/organizations/{org}/shipments`, the bulk label request shape (`POST .../shipments/labels` with
`shipment_ids`), `parcels` as an object, decimal COD/insurance amounts, how an async rejection shows in
`offers[].status = unavailable`, whether the reference lookup's list items carry `custom_attributes`,
`parcels` (a list), `cod` and `insurance` for the match check (if not, every lost-answer retry is
refused as "different data"), the webhook payload keys (`payload.shipment_id`, `payload.tracking_number`)
and the dispatch order body. The 5 000 PLN default locker COD limit (`cod.max_amount`) comes from a third-party page and is not confirmed with InPost.

## Package map

| Piece | Where |
|---|---|
| Handler | `Core45\InPost\Handlers\InPostLockerHandler` (key `inpost_locker`) |
| Points | `Models\PaczkomatPoint` (table `paczkomat_points`), `Points\PointsApiClient`, `Points\PointsSynchronizer` |
| Picker | Livewire `inpost-locker-picker` (`Livewire\InPostLockerPicker`) |
| ShipX | `ShipX\ShipXClient`, `ShipX\ShipXStatusMap`, `Shipments\ShipXShipments`, `Jobs\PollShipXShipment`, `Jobs\RefreshShipXShipment` |
| Webhook | `Http\Controllers\ShipXWebhookController`, route `inpost.shipx.webhook` |
| Admin | `Filament\InPostPlugin`, pages `InPostSettingsPage`, `InPostDispatchOrders` |
| Returns | `Returns\InPostReturns`, `Returns\ReturnsClient`, `Notifications\ReturnCreatedNotification`, `Http\Controllers\ReturnLabelController` |
| Settings | `Settings\InPostSettings` (system setting first, then config) |
| Commands | `inpost:install`, `inpost:uninstall`, `inpost:sync-points`, `inpost:refresh-shipments`, `coreshop:import-paczkomat-points` (deprecated alias) |
