# Tests for core45/coreshop-inpost

The behaviour tests live in `tests/Feature` (helpers in `tests/Support`, namespace
`Core45\InPost\Tests\`): sync, schedule, handler, picker, install/uninstall, migrations,
provider, ShipX and Returns. Every InPost API call is faked with `Http::fake`.

The same tests run in two places.

## Standalone (in a clean clone of this package)

    composer install
    vendor/bin/pest
    vendor/bin/phpstan analyse

core45/coreshop-shipping-core is a private repository (`repositories` in `composer.json`), so
`composer install` needs SSH access to it (there is no hosted CI; run the checks locally).

`tests/TestCase.php` extends shipping-core's Testbench test case and reuses its Coreshop host
fixtures from `vendor/core45/coreshop-shipping-core/tests` (autoload-dev maps `App\`,
`Database\Factories\` and `Core45\Shipping\Tests\` there): the host models, policies, the
`admin` panel the InPost plugin joins, factories and host tables. A host class or column InPost
needs is added to those fixtures in shipping-core.

Two tests check the Coreshop host itself and are skipped standalone: the general settings page
(`ManageSettingsCoexistenceTest`, host `App\Filament\Pages\ManageSettings`) and the webhook
404 log (`WebhookTest`, host `App\Http\Middleware\Log404Errors`).

## In the Coreshop host

    php artisan test --compact vendor/core45/coreshop-inpost/tests

In the Coreshop monorepo the package sits at `packages/coreshop-inpost`, so the path is `packages/coreshop-inpost/tests`. A Composer install runs them only when the vendor copy contains the `tests` directory.

The host's root `tests/Pest.php`, `phpunit.xml` and `autoload-dev` run the tests on its own
`Tests\TestCase` and real kernel, where nothing is skipped.
