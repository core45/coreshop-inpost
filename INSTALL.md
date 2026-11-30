# Install and configure core45/coreshop-inpost

Read this whole file once. Then do the steps in order. Do one step at a time.
Run each command exactly as written. After each command, compare the output with "Expect".

Words used here:
- **doctor** means `php artisan shipping:doctor`.
- **host** means the shop's own code under `app/`, `config/`, `resources/` (the shop that installs the package).
- **owner** means the person who runs the shop. Only the owner has the InPost credentials.
- **anchor** means an exact string. Find it with `grep -rn 'ANCHOR' app resources config`. Never use line numbers.

Never print, log, echo or commit a secret (`INPOST_SHIPX_TOKEN`, `INPOST_RETURNS_CLIENT_SECRET`, the webhook secret). Never invent a value for one. When a step needs a value only the owner has, ask the owner for it and wait.

## Stop conditions

Stop and ask the owner when any of these happens:
- Doctor prints the same failing check id twice after you tried a fix.
- A step needs a change inside `vendor/`. Never edit `vendor/`.
- A migration would drop or rename a column or table that is not from this package or shipping-core.
- A `shippings` row holds a `handler` key that no installed package registers (doctor id `core.handlers_registered`).
- You are on production (`APP_ENV=production`) and a step runs `php artisan migrate`, or writes the `.env` file.
- `inpost:install` needs a shipping id and you cannot tell from its table which row is the locker method. Never guess N.
- `inpost:install` or `inpost:sync-points` fails twice in a row.
- A command prints a PHP error that this file does not mention.

## Step 0: Read-only check

```bash
php artisan shipping:doctor --json
echo "exit=$?"
```

Expect: one JSON object `{"ok": ..., "checks": [...]}` and then `exit=0` or `exit=1`.
Exit 0 alone is not enough: another carrier package can make doctor pass in a shop where InPost is not installed. Check that InPost's own checks are present:

```bash
php artisan shipping:doctor --json | jq -e '.ok and ([.checks[].id | select(startswith("inpost."))] | length > 0)'
```

If it prints `true`: the shop is already installed. Stop. Report "already installed".
If it prints `false` because no `inpost.*` id is listed: the package is not installed or not loaded. Go to Composer.
If the command is not found (`There are no commands defined in the "shipping" namespace`): go to Composer.

Each check in `checks` has: `id`, `passed`, `severity` (`error` or `warning`), `message`, `file`, `anchor`, `fix`, `install_section`.
Only a failed check with severity `error` makes the exit code 1. A warning never does.
`install_section` names the section of an INSTALL.md that explains the fix. For `core.*` and `host.*` ids it is a section of `vendor/core45/coreshop-shipping-core/INSTALL.md` (`Composer`, `Migrations`, `Host adoption`). For `inpost.*` ids it is a section of this file. The names in this file are exactly: `Composer`, `Boost`, `Migrations`, `Bind the row`, `Points sync and schedule`, `Host adoption`, `ShipX credentials`, `Webhook`, `Queue`, `InPost settings page`, `Returns`.

Where each InPost check is explained (the doctor's own `install_section` may be empty on an older package version; use this table then):

| Check id | Severity | Section |
|---|---|---|
| `inpost.diagnose_failed` | error | Migrations |
| `inpost.host_model_leftover`, `inpost.host_picker_leftover` | error | Host adoption |
| `inpost.picker_missing` | error | Composer |
| `inpost.locker_row_unbound`, `inpost.no_bound_row` | error, warning | Bind the row |
| `inpost.points_empty`, `inpost.sync_cron_invalid`, `inpost.sync_stale` | warning | Points sync and schedule |
| `inpost.shipx_not_configured`, `inpost.shipx_credentials_incomplete`, `inpost.shipx_organization` | warning, error, error | ShipX credentials |
| `inpost.shipx_webhook_secret_missing`, `inpost.shipx_webhook_secret_invalid`, `inpost.shipx_webhook_url`, `inpost.shipx_trusted_proxies_wildcard` | warning, error, passed (hint), error or warning | Webhook |
| `inpost.shipx_queue_sync` | warning | Queue |
| `inpost.shipx_sender_incomplete`, `inpost.shipx_pickup_incomplete` | warning | InPost settings page |
| `inpost.returns_not_configured`, `inpost.returns_credentials_incomplete`, `inpost.returns_organization_id_invalid`, `inpost.returns_token_refused`, `inpost.returns_unreachable`, `inpost.returns_expiration_days`, `inpost.returns_sandbox_mismatch` | warning or error | Returns |

Doctor output on a shop where no migration of either package has run yet (example output; `--json` shows the same checks as objects):

```
[FAIL] core.column: The shippings.handler column does not exist.
       file: database/migrations
       anchor: add_handler_to_shippings_table
       fix: Run php artisan migrate (shipping-core loads its migration automatically).
       install: Migrations
[FAIL] core.handlers_registered: Cannot check handlers: the shippings.handler column is missing.
[FAIL] core.shipments_tables: Missing tables: shipments, shipment_events.
[PASS] core.legacy_constant: DELIVERY_POINT_SHIPPING_ID is no longer used.
[PASS] host.adoption.marker: Host adoption marker is 1.
[PASS] core.payment_rules: payment_rules is well formed.
[PASS] core.payment_rules.handlers: Every on_delivery_by_handler key is a registered handler.
[FAIL] inpost.diagnose_failed: The InPost locker checks could not run (missing table or column?): shippings.handler does not exist
       anchor: inpost_locker
       fix: Run php artisan migrate --pretend, then php artisan migrate, then re-run php artisan shipping:doctor.
8 checks: 4 passed, 0 warnings, 4 errors. FAILED
```

Until migrations ran, the only InPost check is `inpost.diagnose_failed`. The rest of the `inpost.*` checks appear after Migrations.

## Composer

1. Check that BOTH packages are required directly in the root `composer.json` (not only in `require-dev`, not only as a dependency):

```bash
jq -e '.require["core45/coreshop-shipping-core"], .require["core45/coreshop-inpost"]' composer.json
echo "exit=$?"
```

Expect when both are installed: two version strings such as `"@dev"` or `"^1.0"`, then `exit=0`. When one is missing: `null` is printed for it and `exit=1`. Boost ignores packages that are only pulled in as dependencies, so both entries must be in the root `require`.

If `jq` is not installed (`command -v jq` prints nothing), use this and read the result by eye: `php -r '$c = json_decode(file_get_contents("composer.json"), true); var_dump($c["require"]["core45/coreshop-shipping-core"] ?? null, $c["require"]["core45/coreshop-inpost"] ?? null);'`. Expect two strings, not `NULL`.

2. If either is missing, run:

```bash
composer require core45/coreshop-shipping-core core45/coreshop-inpost
```

Expect: `Package operations` and no error. On a resolution error, stop and report the full message.

3. Confirm Laravel found both service providers:

```bash
php artisan list | grep -E "inpost|shipping"
```

Expect these lines (the description text may differ a little):

```
  inpost:install            Bind a shipping method to InPost lockers and run the first points sync
  inpost:refresh-shipments  Refresh the status of unfinished InPost shipments from ShipX
  inpost:sync-points        Sync InPost points (parcel lockers) from the InPost API; ...
  inpost:uninstall          Deactivate and unbind the InPost locker shipping rows (points and orders are kept)
  shipping:doctor           Check that shipping-core and the registered shipping handlers are installed correctly
```

If `inpost:install` is missing, run `php artisan package:discover` and check again. If doctor id `inpost.picker_missing` fails, the same fix applies: the provider `Core45\InPost\InPostServiceProvider` is not loaded, or Livewire is not installed.

Accept: the five commands above are listed.

## Boost (only if boost.json exists)

1. Check:

```bash
ls boost.json
```

If the file does not exist, skip to Migrations.

2. Add both packages and both skills. This command is idempotent (running it twice adds nothing twice) and creates a missing array:

```bash
jq '.packages = ((.packages // []) + ["core45/coreshop-shipping-core", "core45/coreshop-inpost"] | unique) | .skills = ((.skills // []) + ["coreshop-shipping-development", "coreshop-inpost-install"] | unique)' boost.json > boost.json.new && mv boost.json.new boost.json
```

   Note: `unique` sorts the two arrays. That is harmless, but the diff will show reordered lines. `jq` also rewrites indentation to 2 spaces; accept it.

   Without `jq`: open `boost.json` and add `"core45/coreshop-shipping-core",` and `"core45/coreshop-inpost",` as new lines inside the `"packages": [ ... ]` array, and `"coreshop-shipping-development",` and `"coreshop-inpost-install",` inside `"skills": [ ... ]` (create `"skills": []` next to `"packages"` if it is missing). No trailing comma after the last item.

3. Check the result:

```bash
jq -e '(.packages | index("core45/coreshop-shipping-core")) != null and (.packages | index("core45/coreshop-inpost")) != null and (.skills | index("coreshop-shipping-development")) != null and (.skills | index("coreshop-inpost-install")) != null' boost.json
```

Expect: `true`. Anything else (or `jq: error`): the JSON is broken; restore with `git checkout boost.json` only if it was clean before you started, otherwise stop and ask.

4. Run:

```bash
php artisan boost:update
```

Expect: no error. The skill appears under `.claude/skills/coreshop-inpost-install/` (Claude Code) and `.agents/skills/coreshop-inpost-install/` (Codex and others), and the package guideline is added to `CLAUDE.md` / `AGENTS.md`.

Accept: `ls .claude/skills/coreshop-inpost-install/SKILL.md` prints the path (or `.agents/skills/...` for agents other than Claude Code).

## Migrations

Both packages load their own migrations. You never publish them.

- shipping-core adds the nullable `shippings.handler` column and the tables `shipments` and `shipment_events`.
- core45/coreshop-inpost keeps `paczkomat_points` (`create_paczkomat_points_table`) and adds search columns (`add_search_columns_to_paczkomat_points_table`: `city`, `postcode`, `street`) and `missing_since` (`add_missing_since_to_paczkomat_points_table`). All of them guard with `Schema::hasTable` / `hasColumn`, so they are safe on a shop that already has the table from the old host code.

1. Show what would run:

```bash
php artisan migrate --pretend
```

Expect: `--pretend` prints each pending migration as a header line (the migration file name followed by dots), and under it one indented line per SQL statement, starting with `⇂`. The statements belong to the header line above them. Example output (shortened; the shop's own pending migrations will differ):

```
  2026_11_28_000000_add_handler_to_shippings_table ...........................
  ⇂ alter table `shippings` add `handler` varchar(50) null
  ⇂ alter table `shippings` add index `shippings_handler_index`(`handler`)
  2026_11_28_000001_drop_old_example_table ...................................
  ⇂ drop table if exists `old_example_table`
  2026_11_28_100000_create_shipments_table ...................................
  ⇂ create table `shipments` (...)
  2026_11_29_000000_add_search_columns_to_paczkomat_points_table .............
  ⇂ alter table `paczkomat_points` add `city` varchar(255) null
  2026_11_29_000100_add_missing_since_to_paczkomat_points_table ..............
  ⇂ alter table `paczkomat_points` add `missing_since` timestamp null
```

The migrations of the two packages are: `add_handler_to_shippings_table`, `create_shipments_table`, `create_shipment_events_table`, and (InPost) `create_paczkomat_points_table` (only when the table does not exist), `add_search_columns_to_paczkomat_points_table`, `add_missing_since_to_paczkomat_points_table`. Other pending migrations of the shop may also be listed, as in the example (the `drop_old_example_table` one is not from these packages). A shop may also carry its own migration that binds a row to the handler (for example a `bind_locker_shipping_to_inpost_handler`); that is not an error. That host migration throws when `shippings.handler` is missing, so run the package migrations first.

Read the header lines first. A `drop` or `rename` statement under a header that is **not** one of the package migrations: stop and ask the owner before step 3, because `php artisan migrate` runs every pending migration, not only these (in the example above it would drop `old_example_table`). To list only the headers and the destructive statements:

```bash
php artisan migrate --pretend | grep -iE '^\s+[0-9]{4}_[0-9]{2}_[0-9]{2}_|drop |rename '
```

2. If `APP_ENV=production`, stop and ask the owner before step 3.
3. Run:

```bash
php artisan migrate
```

Expect: a line ending in `DONE` for each pending migration, including the ones of these packages. `add_search_columns_to_paczkomat_points_table` backfills `city`, `postcode` and `street` for every stored point row (about 35 000 rows on a shop that already has the table) in chunks, inside transactions, so it takes noticeably longer than a normal migration. `create_paczkomat_points_table` keeps its old filename, so a shop that already ran it skips it. The package migrations never bind a shipping row.

4. Check:

```bash
php artisan shipping:doctor
```

Expect: `[PASS] core.column` and `[PASS] core.shipments_tables`, and `inpost.diagnose_failed` gone. Other InPost checks may now fail or warn: the next sections fix them.

Accept: `php artisan shipping:doctor --json | jq -e '[.checks[] | select(.id == "core.column" or .id == "core.shipments_tables") | .passed] | all'` prints `true`.

## Bind the row

`inpost:install` binds one `shippings` row to the handler key `inpost_locker` (or creates one), then runs the first points sync. It never runs migrations, never guesses the row, and is idempotent (a second run prints `[already done]` lines).

1. Look first. This writes nothing:

```bash
php artisan inpost:install --dry-run
```

Expect (after Migrations), a table of every shipping row, then one of three outcomes:

```
Dry run: nothing will be changed.
[already done] Database tables are in place.
+----+----------------+---------+--------+
| id | name           | handler | active |
+----+----------------+---------+--------+
| 1  | Courier        | -       | yes    |
| 4  | Paczkomat      | -       | yes    |
+----+----------------+---------+--------+
No shippings row is bound to 'inpost_locker'. Rows named like a locker method: 4. Choose one and run php artisan inpost:install --shipping-id=N, or create a new row with --create.
[would] Run the first points sync (php artisan inpost:sync-points).
```

(The table values above are an example; yours come from the shop's `shippings` and `shipping_translations` tables.) Outcomes:
- A line `[already done] shippings row(s) N already use the 'inpost_locker' handler.`: the row is bound. Go to the next section.
- A hint `Rows named like a locker method: N.` and exactly one row that is clearly the Paczkomat method: that is a candidate, not a decision. Confirm with the name column. If the name does not clearly say InPost or Paczkomat, or two rows could be the locker method, stop and ask the owner.
- `No row is named like a locker method.`: ask the owner whether the shop already has a locker row under another name. If it has none, use `--create`.

On a shop whose migrations are still pending the dry run prints instead:

```
Dry run: nothing will be changed.
Missing shippings.handler, paczkomat_points.city, paczkomat_points.missing_since. Run php artisan migrate --pretend, check the output, then php artisan migrate, and run this command again.
```

and exits 1: go back to Migrations.

2. Bind the row the owner or the table identified. Use exactly one of these:

```bash
php artisan inpost:install --shipping-id=4
```

Use the real id from the table (`4` is the example). Or, when the shop has no locker row:

```bash
php artisan inpost:install --create
```

`--create` makes a new row with price 0 that is **inactive**, named like the translated `Paczkomat` default. It never activates anything. Tell the owner to set the price or the zone rates in the admin panel and then activate the row.

The same binding can be done by hand in the admin panel: Shipping, edit the method, field **Handler** (a select fed from the registry), pick the InPost locker handler. An empty handler is an ordinary zone-priced method. A row whose handler is not installed is hidden from customers on purpose (fail closed) and the form shows a notice. `inpost:install` does the same and also runs the first points sync, so prefer it. Price and active flag of the row are the owner's job.

Rules:
- `--shipping-id` and `--create` are exclusive. `--shipping-id` must be a positive whole number.
- A row already bound to another handler is refused. Do not unbind it yourself: that is the other package's `uninstall` command and the owner's decision.
- `--force` is only for binding a **second** row while another row already uses `inpost_locker` (customers then see two locker methods). Never add `--force` on your own. Use it only when the owner asked for two locker methods.
- The order inside the command is: validate, first sync, bind. A failed first sync leaves the row unbound and prints `The shippings row was left unbound because the first sync failed.` Fix the cause (usually network access to `https://api-pl-points.easypack24.net`) and run it again.

Expect: `[done] Bound shippings row 4 to the 'inpost_locker' handler.` (or `[done] Created shippings row N bound to 'inpost_locker'. It is inactive with price 0: ...`), the sync output, and `Next: run php artisan shipping:doctor and fix what it reports.`

I have not run the live sync against the real InPost API in this file's validation: the dry run is the only part shown with real output. The first sync fetches about 35 000 points (70 pages of 500 on 2026-11-29) and can take several minutes.

Accept: `php artisan shipping:doctor --json | jq -e '[.checks[] | select(.id == "inpost.no_bound_row" or .id == "inpost.locker_row_unbound") | .passed] | all'` prints `true` (both ids may be absent when they pass; `all` of an empty list is `true`).

## Points sync and schedule

Customers can choose only points with status `Operating`.

1. Check that the schedule contains the sync and the shipment refresh:

```bash
php artisan schedule:list | grep inpost
```

Expect (real output; the "Next Due" text follows your locale):

```
  0    3   * * *  php artisan inpost:sync-points ....... Next Due: 41 minutes from now
  15   */2 * * *  php artisan inpost:refresh-shipments  Next Due: 1 hour from now
```

With shipping-core installed the list also holds the daily return expiry (real output; the "Next Due" text follows your locale):

```
  40   4   * * *  php artisan shipping:expire-returns ... Next Due: 2 hours from now
```

`php artisan schedule:list | grep -i return` shows it.

The first line is gone when `INPOST_SYNC_ENABLED=false`; the second when `INPOST_SHIPX_REFRESH_ENABLED=false` or ShipX has no credentials. Neither line is needed to pass doctor, but both are needed in production.

2. The schedule only runs if the server calls `php artisan schedule:run` every minute (cron entry `* * * * * cd /path/to/shop && php artisan schedule:run >> /dev/null 2>&1`, or `php artisan schedule:work` under a process manager). You cannot see that from inside the shop. Ask the owner or the host admin to confirm it. Doctor id `inpost.sync_stale` warns when the last successful sync is older than twice the schedule interval.

3. Doctor ids: `inpost.points_empty` (no operating point stored): run `php artisan inpost:sync-points` and read its output. `inpost.sync_cron_invalid`: set `INPOST_SYNC_CRON` to a five-field cron expression such as `0 3 * * *`, or remove it. `inpost.sync_stale`: run the sync by hand, then check the cron entry from step 2.

`inpost:sync-points` changes nothing unless the whole list was fetched and looks complete. Lowering `--min-ratio` (default 0.9) and `--force` loosen only the "fewer operating points than before" guard. Use `--force` only after the owner has seen the refusal message and agrees.

## Host adoption

If doctor shows failed checks with `install: Host adoption`, or any `core.*` / `host.*` check fails other than the migration ones, open `vendor/core45/coreshop-shipping-core/INSTALL.md` and follow its section `Host adoption` (and `Config`, `Payment rules`, `Shipments` when it says so). It is a loop: fix only the **first** failed check, run doctor again, repeat. Do not apply two of its pairs between two doctor runs.

Two InPost-specific failures belong here:

- `inpost.host_model_leftover`: the host still has its own `App\Models\PaczkomatPoint`. Anchor: `App\Models\PaczkomatPoint`. Use `Core45\InPost\Models\PaczkomatPoint` (same `paczkomat_points` table) everywhere and delete the host model, its factory and its policy. Find users with `grep -rn "Models.PaczkomatPoint" app tests database resources`. In host tests, the old factory state `inactive()` is `nonOperating()` on the package factory.
- `inpost.host_picker_leftover`: the host still has the old `paczkomat-delivery-point-search` Livewire component. Mount the picker from the handler instead: `<livewire:dynamic-component :is="$handler->pickerComponent()" />` (this is Pair 7 of the shipping-core file), then delete the old class and its blade view.

Both checks list the files they found in their message. Do not delete files the message does not list.

Also in Host adoption: the host's order creator must write `order_items.shipment_line_key` (Pair 12 of the shipping-core file), so cash on delivery is split per parcel; doctor id `core.order_items_line_key` warns when the column is missing. The URL prefix `/inpost` belongs to this package (the signed return label link): the host must not route its own pages there, and its redirect rules and 404 log must treat it as reserved.

If the host registers its own `inpost_locker` handler (an error `Shipping handler key "inpost_locker" is already registered` or a logged warning that the key is kept), set `INPOST_REGISTER_HANDLER=false` in `.env` only until the host registration is removed, then turn it back on. Never leave it `false` in production: with it `false`, the package handler is not registered and the install command prints a warning.

Accept: no failed check with `install: Host adoption`, and `php artisan test --compact --filter=Shipping` passes.

## ShipX credentials

Shipments, labels, tracking, cancel and courier pickups need InPost's ShipX API. Without credentials the shop still sells to lockers and only these shipment features stay off (doctor id `inpost.shipx_not_configured` is a warning).

Ask the owner for these values. They come from the InPost Manager (Moje konto > API). **Do not invent them, do not guess them, do not print them back, and never put them in `system_settings`, config files, tests or logs. They go in `.env` only.**

| `.env` key | What | Where it comes from |
|---|---|---|
| `INPOST_SHIPX_TOKEN` | ShipX API token | InPost Manager, Moje konto > API |
| `INPOST_SHIPX_ORGANIZATION_ID` | Numeric organization id the token belongs to | InPost Manager |
| `INPOST_SHIPX_SANDBOX` | `true` uses `sandbox-api-shipx-pl.easypack24.net`, `false` (default) uses `api-shipx-pl.easypack24.net` | Ask the owner: a sandbox token only works with `true`, a production token only with `false` |

1. Check what is set, without printing the values:

```bash
grep -cE '^INPOST_SHIPX_(TOKEN|ORGANIZATION_ID)=.+' .env
```

Expect: `2` when both are set, `0` or `1` otherwise. If `.env` does not exist (values come from the host's secret store), ask the owner to confirm instead.

Old key from the `patryk-sawicki/inpost-laravel` SDK: check for it by name only, without printing the value:

```bash
grep -c '^INPOST_API_KEY=' .env
```

Expect: `0`. If it prints `1`, tell the owner: this package does not read `INPOST_API_KEY`; the line can go once `INPOST_SHIPX_TOKEN` is set. If the old token was ever committed to git (`git log --all -S INPOST_API_KEY --oneline` lists commits), tell the owner it is leaked and must be replaced by a newly generated token in the InPost Manager. Never copy the old value into `INPOST_SHIPX_TOKEN` yourself, and never print it.

2. If a value is missing, ask the owner for it. When the owner gives it, add or replace the line in `.env` (on production, only if the owner told you to touch the production `.env`). Then clear the config cache if the shop caches config:

```bash
php artisan config:clear
```

3. Run doctor. Expect `inpost.shipx_not_configured` and `inpost.shipx_credentials_incomplete` gone. Doctor id `inpost.shipx_organization` calls `GET /v1/organizations/{id}` on the ShipX base URL: if it fails, the token, the organization id or the sandbox flag is wrong. Ask the owner to re-check all three together. Do not retry in a loop.

Only one of the two set: `inpost.shipx_credentials_incomplete` is an **error**. Set both or remove both.

Before going live, smoke-test with a sandbox token and `INPOST_SHIPX_SANDBOX=true` (the README lists what has not been verified against the live API yet). Then switch to the production token and `false`.

Accept: doctor shows neither `inpost.shipx_not_configured` nor `inpost.shipx_credentials_incomplete` as failed.

## Webhook

Optional but recommended: InPost calls the shop when a shipment status changes. Without it, status changes arrive only through the scheduled `inpost:refresh-shipments` (every 2 hours by default).

1. Generate the secret (32+ characters; the route accepts 16 to 200 letters, digits, `-` or `_`, and anything else turns the webhook off):

```bash
php -r 'echo bin2hex(random_bytes(24));'
```

Expect: 48 hex characters. Put the value in `.env` as `INPOST_SHIPX_WEBHOOK_SECRET=<value>`. Do not print it again afterwards and do not paste it into your report.

2. `TRUSTED_PROXIES`. The webhook allows only InPost's source range (`INPOST_SHIPX_WEBHOOK_CIDR`, default `91.216.25.0/24`), judged by the request IP. Behind a proxy or CDN, `TRUSTED_PROXIES` must list the proxy addresses **explicitly** (comma-separated IPs or CIDR ranges). A trust-any-peer value (`*`, `**`, `REMOTE_ADDR`, `0.0.0.0/0`, `::/0`) lets a client forge its IP: doctor id `inpost.shipx_trusted_proxies_wildcard` is an error while the webhook is on. The proxy addresses are the host admin's to give: ask the owner. Never set a wildcard to make the error go away. A shop without a proxy leaves `TRUSTED_PROXIES` empty.

3. Check the route:

```bash
php artisan route:list --path=webhooks
```

Expect a line (the route is outside the `web` group: no session, no CSRF; rate limit 120 per minute per IP):

```
  GET|POST|HEAD webhooks/inpost/shipx/{secret} inpost.shipx.webhook › Core45\InPost\Http\Controllers\ShipXWebhookController
```

4. Doctor id `inpost.shipx_webhook_url` prints the URL to paste. The URL is `https://<shop>/webhooks/inpost/shipx/<INPOST_SHIPX_WEBHOOK_SECRET>`. Give it to the owner in a form that does not leave the conversation, and tell the owner to paste it into the InPost Manager (Moje konto > API > Webhook). Doctor cannot tell whether the URL was saved in the InPost Manager: ask the owner to confirm.

5. After the owner saved the URL in the InPost Manager, which makes a GET check, you can test the route from the shop's own server:

```bash
curl -s -o /dev/null -w '%{http_code}\n' "https://<shop>/webhooks/inpost/shipx/<secret>"
```

Expect: `200` from an address inside `INPOST_SHIPX_WEBHOOK_CIDR`. From anywhere else it is `403`. With a wrong secret it is `404`. A `403` from your own machine is the correct answer, not a fault. Do not paste the secret into a shared terminal log.

Accept: doctor shows neither `inpost.shipx_webhook_secret_invalid` nor `inpost.shipx_trusted_proxies_wildcard` as failed. The warning `inpost.shipx_webhook_secret_missing` is the only one allowed to stay, and only when the owner decided not to use the webhook.

## Queue

`PollShipXShipment` (waits until InPost confirms a shipment) and `RefreshShipXShipment` (re-reads a shipment after a webhook) are queued jobs. With `QUEUE_CONNECTION=sync` nothing is polled and webhook re-reads run inside the webhook request (doctor id `inpost.shipx_queue_sync`, a warning).

1. Check:

```bash
php artisan config:show queue.default
```

Expect: a value other than `sync` (for example `database` or `redis`).

2. A worker must be running (`php artisan queue:work` under Supervisor or systemd, or Horizon). You cannot see that from inside the shop: ask the owner or the host admin to confirm.

## InPost settings page

Filament page `admin/inpost-settings` (route name `filament.admin.pages.inpost-settings`). The user needs the `update` ability on the host's `SystemSetting` model (the host's policy; in a Filament Shield shop typically `Update:SystemSetting`). The page stores per-client values in `system_settings` (keys `inpost.*`) and each falls back to config. Courier pickups are ordered on `admin/inpost-dispatch-orders`.

Ask the owner for these values. They are business choices, not defaults to copy:

- **Sending method**: how parcels reach InPost. `parcel_locker` (drop at a locker), `pop` (drop at a point) or `dispatch_order` (courier pickup). For `parcel_locker` and `pop`, ask for the drop-off point code (for example `KRA01M`). For `dispatch_order`, the pickup address must be complete (doctor id `inpost.shipx_pickup_incomplete`).
- **Sender data**: name, company, street, building number, city, postcode, phone, email. Doctor id `inpost.shipx_sender_incomplete` (warning) lists the missing fields. Without sender data, ShipX uses the organization's own data from the InPost Manager.
- **Parcel size and label**: default parcel template (small, medium, large), label format (`Pdf`, `Zpl`, `Epl`) and type (`normal`, `A6`).
- **Insurance and pay at the locker**: default insurance in grosze (empty is none), whether pay at the locker (cash on delivery) is on, and its highest total in grosze (default 500000 = 5 000 PLN, to be checked against the shop's InPost contract).
- **Order status sync**: whether a confirmed shipment moves the order to SHIPPED and mails the tracking link, and whether an all-delivered order becomes DELIVERED. On by default. It is shipping-core's setting `shipping.order_status_sync`.

The page subheading explains this, and each field is marked "Default" (follows config or `.env`) or "Set on this page". Only values that differ from the config default are stored. An emptied field removes the row, so a later `.env` change still applies.

Pay at the locker also needs the payment rule in `config/coreshop-shipping.php` `payment_rules.on_delivery_by_handler['inpost_locker']` to hold the id of the shop's "pay at the locker" payment method. Use the id from the shop's payment methods table; never copy another shop's id. See `Payment rules` in the shipping-core file. Doctor id `core.payment_rules` fails when it does not match. The locker id is offered only for a locker line that is the bulk line (or a cart whose physical separate lines are all lockers), while pay at the locker is on and the charge is at or below the limit; only PLN has a limit, so another charge currency never offers it. Courier cash on delivery is not offered for a locker. If the shop uses the locker payment method of `core45/coreshop-offline-payments`, `OFFLINE_PACZKOMAT_ENABLED=false` removes it from the offered methods.

Accept: the page `admin/inpost-settings` opens for an admin (`php artisan route:list --path=inpost` lists it), and `inpost.shipx_sender_incomplete` and `inpost.shipx_pickup_incomplete` are not failed (or the owner decided to keep them as warnings).

## Returns

**Optional, per client.** Only a client that has an InPost Returns agreement can use it. If the owner does not know about such an agreement, skip this section: doctor id `inpost.returns_not_configured` is a warning that passes, and the Create return action stays hidden.

Ask the owner (or the InPost Integration Team contact or Account Manager the owner works with) for:

| `.env` key | What |
|---|---|
| `INPOST_RETURNS_CLIENT_ID` | OAuth2 client id (scopes `api:returns:read api:returns:write`) |
| `INPOST_RETURNS_CLIENT_SECRET` | OAuth2 client secret. Never print it |
| `INPOST_RETURNS_ORGANIZATION_ID` | The organization **UUID** of the Returns account, e.g. `a1b2c3d4-e5f6-7890-abcd-ef1234567890`. Not the numeric ShipX id |
| `INPOST_RETURNS_SANDBOX` | `true` uses `https://stage-api.inpost-group.com`, `false` (default) uses `https://api.inpost-group.com` |
| `INPOST_RETURNS_DROP_OFF_CODE` | `true` (default): the customer gets a drop-off code for a locker. `false`: a link to a printable label |
| `INPOST_RETURNS_EXPIRATION_DAYS` | Days a return stays valid. Default 14, from 7 to 60 (the mailed label link lives at most 60 days) |
| `INPOST_RETURNS_CLIENT_PREFIX` | Optional per-shop prefix of the return reference (`<prefix>-<row id>`). Empty: the slug of `APP_NAME`. Set it when several shops share one InPost account |

Set the first three together, or none of them. Doctor ids: `inpost.returns_credentials_incomplete` (error: some but not all set), `inpost.returns_organization_id_invalid` (error: not a UUID), `inpost.returns_token_refused` (error: InPost answered 4xx to the token request; the credentials or the sandbox flag are wrong), `inpost.returns_unreachable` (warning: network problem or a 5xx), `inpost.returns_expiration_days` (warning: not a number from 7 to 60), `inpost.returns_sandbox_mismatch` (warning: `INPOST_RETURNS_SANDBOX` differs from `INPOST_SHIPX_SANDBOX` while ShipX is configured; set both the same). Doctor makes two network calls, both only when the matching credentials are set: `inpost.shipx_organization` (ShipX) and the Returns token request (`inpost.returns_token_refused` / `inpost.returns_unreachable`).

Accept: doctor shows no failed `inpost.returns_*` error. With no Returns agreement, `inpost.returns_not_configured` is the only `returns` line and it is a warning.

The package's README says which parts of Returns are **not verified against the live API yet** (no Returns credentials). Tell the owner so before the first real return.

## Privacy

Tell the owner, and add to your report:
- The receiver's name, email and phone are sent to InPost when a shipment is created. The shop's privacy policy must name InPost as a recipient.
- With Returns on, the customer's name, email and phone go to InPost (`api.inpost-group.com`, InPost Global). The privacy policy must name them too.
- Nothing is logged: no request, header, body or token.

Do not edit the privacy policy text yourself unless the owner asks.
- Host duty, not done by the package: `/inpost` URLs and the webhook URL carry tokens or personal data, so the host's 404 log and Telescope must not record them. Check with `grep -rn "inpost\|webhooks" config/telescope.php app/` (and the host's 404 logger), then report what you found; do not change the host's logging yourself unless the owner asks.

## Verify

```bash
php artisan shipping:doctor
echo "exit=$?"
php artisan test --compact --filter=InPost
```

Expect: doctor ends with `N checks: N passed, N warnings, 0 errors. OK` and `exit=0`. Warnings are fine when they are the optional ones the owner chose to skip (`inpost.shipx_not_configured`, `inpost.shipx_webhook_secret_missing`, `inpost.returns_not_configured`, `inpost.shipx_sender_incomplete`). Tests: all green. The tests live in the package's `tests/Feature/` directory (`vendor/core45/coreshop-inpost/tests/Feature/`; in the Coreshop monorepo `packages/coreshop-inpost/tests/Feature/`), run in the host suite on in-memory SQLite and never call InPost. To run them by path: `php artisan test --compact vendor/core45/coreshop-inpost/tests` (monorepo: `packages/coreshop-inpost/tests`). If a test fails, fix the host code, not the test. Do not run the host's full suite; ask the owner to run it.

Then walk the storefront once (or ask the owner to): `php artisan inpost:sync-points`; add a product; choose the locker shipping method; the picker appears and a search by city finds lockers; the payment selector offers online methods and, within the COD limit, pay at the locker; place the order and check that `orders.data['delivery_point']` holds the locker.

Report to the owner: the row you bound or created (id and name) and whether it is active; which of ShipX, webhook, queue, schedule, settings and Returns are done, skipped or waiting for the owner; the warnings that remain.

## Recovery

| Symptom | Cause | Fix |
|---|---|---|
| `inpost:install` prints `Missing shippings.handler, ...` | Migrations did not run | See Migrations. |
| `inpost:install` prints `shippings row N is bound to the 'x' handler` | The row belongs to another carrier package | Pick another row, or ask the owner. Never unbind it yourself. |
| `inpost:install` prints `already use the 'inpost_locker' handler. Binding row N too gives customers two locker methods` | A bound row exists | Stop. Ask the owner whether two locker methods are wanted. Only then add `--force`. |
| `inpost:sync-points` refuses ("not provably complete", "no operating point", "fewer operating points than ...") | The API answered a short, changed or empty list. It changed nothing | Run it again after a few minutes. If it refuses twice, show the message to the owner. `--force` only with the owner's agreement. Stored points are never deleted by a refusal. |
| Doctor `inpost.sync_stale` | The scheduled sync did not run or keeps refusing | Run `php artisan inpost:sync-points` and read it, then check `schedule:run` is called every minute. |
| A customer sees no locker method | The row is inactive, has no price or zone rate, or has no `handler` | `inpost:install --dry-run` shows the row; activation and prices are the owner's. |
| A customer sees no points in the picker | No operating points stored | `inpost.points_empty`: run the sync. |
| `inpost.points_empty` right after `migrate` on a shop whose own migration bound the row | `inpost:install` never ran, so the first sync never ran | Run `php artisan inpost:sync-points` once. |
| The `.env` still has `INPOST_API_KEY` | Key of the old `patryk-sawicki/inpost-laravel` SDK; this package does not read it | See ShipX credentials. The owner moves to `INPOST_SHIPX_TOKEN` (a new token if the old one was ever committed) and deletes the line. |
| A shipment shows "outcome unknown" or stays without a carrier id | The ShipX call timed out or answered 5xx, or the reference listing was malformed or incomplete (up to 10 pages of 100); the row is claimed and no parcel is created | After 10 minutes the admin Retry works. The retry looks the shipment up by its reference first, so it does not create a second parcel. If InPost says the existing parcel has other data (point, size, COD, insurance), the retry is refused with a message naming it: cancel that parcel in the InPost Manager, then Retry. |
| A shipment turned Failed with InPost's message | InPost rejected it (4xx), or every offer was unavailable | Read the `error` on the shipment, fix the cause (receiver phone must be a 9-digit Polish number, over 25 kg is refused, address), then Retry. |
| A courier pickup (`dispatch_order`) shows no result, or its shipments stay claimed | The call to InPost got no answer | The claim is kept on purpose. The owner checks the InPost Manager, then uses "I checked the InPost Manager" on the InPost courier pickups page (offered after the call has certainly ended). Never release a claim from code. The pickup number arrives later (Refresh pickup). |
| Status changes arrive late or never | Webhook off, wrong URL, source IP not in the range, queue worker not running | Check Webhook and Queue. `inpost:refresh-shipments` still updates unfinished shipments every 2 hours (shipments from the last 45 days). |
| The webhook answers 404 | Secret wrong, unset, or not 16 to 200 letters, digits, `-`, `_` | Check `INPOST_SHIPX_WEBHOOK_SECRET` and the URL in the InPost Manager. |
| The webhook answers 403 | Source IP not in `INPOST_SHIPX_WEBHOOK_CIDR`, or `TRUSTED_PROXIES` hides the real IP | List the proxy addresses explicitly in `TRUSTED_PROXIES`. Never use a wildcard. |
| Create return is missing | Returns not configured, or the shipment is not delivered or ready for pickup, or a return is open | See Returns. A refused return (4xx) is Failed and Create return is offered again. A timeout or 5xx keeps the return open with an unknown outcome; Retry opens after 10 minutes and asks you to tick "I checked the InPost Returns panel and there is no return for this order". If the panel has the return (look for the `clientId` and order number the dialog names), use **Enter existing return id** instead: it reads the return, nothing is registered twice. A return past its expiry and still unused no longer blocks a new one, and `shipping:expire-returns` cancels it locally. |
| `inpost.returns_token_refused` | Wrong client id, secret or sandbox flag | Ask the owner to re-check the credentials together. |
| A customer's return link answers 403 | The signed link expired or was altered | Create a new return mail from the admin. Never share an unsigned link. |
| A customer's return link answers 410 | The link is valid but the return cannot be served: cancelled, failed, no tracking number yet, or Returns is off | Check the return row; create a new return if it expired. |
| The return mail has not gone out and the row has a note | InPost's answer had neither a drop-off code nor a tracking number | `inpost:refresh-shipments` looks the return up by id and mails once one exists. |
| A customer sees no locker method at checkout, though the row is active and priced | The row has a handler that is not registered (fail closed), or `INPOST_REGISTER_HANDLER=false` | Run doctor (`core.handlers_registered`). Set `INPOST_REGISTER_HANDLER` back to `true` once the host registration is removed. |
| Pay at the locker is not offered | COD switched off, the total is above the limit, the charge currency is not PLN (only PLN has a limit), or the payment rule id does not match | Check `INPOST_COD_ENABLED` or the settings page, the limit, and `payment_rules.on_delivery_by_handler['inpost_locker']` (doctor id `core.payment_rules`). |
| An order has no locker data | Orders store it in `orders.data['delivery_point']` | `data['paczkomat']` is only the legacy copy. If both are missing the order was not placed through a bound locker row. |
| Rolling back the install | | `php artisan inpost:uninstall --dry-run` then `php artisan inpost:uninstall`: it deactivates the rows bound to `inpost_locker` and clears their handler. It keeps the points table, shipments and orders. Then `composer remove core45/coreshop-inpost` if the owner agrees. Never drop `paczkomat_points`, `shipments` or `shipment_events` without a backup. |
