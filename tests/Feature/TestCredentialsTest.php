<?php

declare(strict_types=1);

/**
 * phpunit.xml blanks the InPost credentials, so a developer's real ShipX or Returns keys in
 * .env never reach a test (a stray call would hit the real organization).
 */
it('runs every test without the InPost credentials from .env', function (): void {
    foreach ([
        'inpost.shipx.token', 'inpost.shipx.organization_id', 'inpost.shipx.webhook_secret',
        'inpost.returns.client_id', 'inpost.returns.client_secret', 'inpost.returns.organization_id',
    ] as $key) {
        expect(config($key))->toBeEmpty("{$key} must be empty in tests");
    }
});
