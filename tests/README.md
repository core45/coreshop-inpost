# Tests for core45/coreshop-inpost

The behaviour tests live in this package (`tests/Feature`, helpers in `tests/Support`,
namespace `Core45\InPost\Tests\`): sync, schedule, handler, picker, install/uninstall,
migrations, provider, ShipX and Returns. Every InPost API call is faked with `Http::fake`.

They still run against the host application (Stoplast): the handler type-hints the host's
`App\Models\Currency`, `inpost:install` writes the host's `shippings` rows and the tests use the
host's models and factories. They are wired into the host `Feature` testsuite
(`phpunit.xml`), `tests/Pest.php` and the root `autoload-dev`.

Run from the host:

    php artisan test --compact packages/coreshop-inpost/tests

A standalone (Testbench) run is a separate, later step.
