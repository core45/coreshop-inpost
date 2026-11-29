{{-- Guideline for core45/coreshop-inpost. Short on purpose: the procedure lives in INSTALL.md. --}}

## Coreshop InPost

- `core45/coreshop-inpost` adds InPost parcel lockers (Paczkomaty) to a Coreshop shop: the `paczkomat_points` table and its nightly sync, the locker picker, the `inpost_locker` shipping handler for `core45/coreshop-shipping-core`, and InPost ShipX shipments (labels, tracking, cancel, courier pickups) and optional InPost Returns.
- To install or configure it, read `vendor/core45/coreshop-inpost/INSTALL.md` first and follow it step by step. It sends you to `vendor/core45/coreshop-shipping-core/INSTALL.md` for host adoption.
- Never edit files under `vendor/`. Never guess the `shippings` row id for `inpost:install`. Never invent, print or log an InPost token, a client secret or the webhook secret: the owner supplies them and they live in `.env` only.
- Both packages must be required directly in the root `composer.json`, or Boost ignores them.
- Done means `php artisan shipping:doctor` exits 0 and `php artisan test --compact --filter=InPost` is green.
- Activate the `coreshop-inpost-install` skill when installing, binding the shipping row, or setting up ShipX, the webhook or Returns.
