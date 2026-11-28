# Tests for core45/coreshop-inpost

The behaviour tests for this package live in the **host** suite, not here, following
`coreshop-payments-core` and `coreshop-shipping-core`: `tests/Feature/Shipping/InPost/`
(sync, schedule, handler, picker, install/uninstall, migration, provider) and
`tests/Feature/Shipping/ImportPaczkomatPointsCommandTest.php` (the deprecated alias). Every
InPost API call is faked with `Http::fake`.

## Why not Testbench here

The handler type-hints the host's `App\Models\Currency`, `inpost:install` writes the host's
`shippings` rows and the tests use the host's `Shipping` factory. Running against the host
tests the real schema. When the package is split into its own repository it will need a
dev-dependency on the host application or a small kernel stub package.
