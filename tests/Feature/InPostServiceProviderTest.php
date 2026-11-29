<?php

declare(strict_types=1);

use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\InPostServiceProvider;
use Core45\Shipping\ShippingHandlerRegistry;
use Core45\Shipping\Tests\Support\FakeShippingHandler;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;

it('is the inpost_locker handler of the booted application', function (): void {
    expect(config('inpost.register_handler'))->toBeTrue()
        ->and(app(ShippingHandlerRegistry::class)->get('inpost_locker'))->toBeInstanceOf(InPostLockerHandler::class);
});

it('registers its handler under inpost_locker while inpost.register_handler is on', function (): void {
    $registry = new ShippingHandlerRegistry;

    app()->getProvider(InPostServiceProvider::class)->registerHandler($registry);

    expect($registry->get('inpost_locker'))->toBeInstanceOf(InPostLockerHandler::class);
});

it('does not register its handler while inpost.register_handler is off', function (): void {
    config(['inpost.register_handler' => false]);
    $registry = new ShippingHandlerRegistry;

    app()->getProvider(InPostServiceProvider::class)->registerHandler($registry);

    expect($registry->all())->toBe([]);
});

it('keeps a handler registered earlier under inpost_locker and logs a warning instead of throwing', function (): void {
    Log::spy();
    $earlier = new FakeShippingHandler(key: 'inpost_locker');
    $registry = new ShippingHandlerRegistry;
    $registry->extend($earlier);

    app()->getProvider(InPostServiceProvider::class)->registerHandler($registry);

    expect($registry->get('inpost_locker'))->toBe($earlier);
    Log::shouldHaveReceived('warning')->once()->withArgs(static fn (string $message): bool => str_contains($message, "'inpost_locker'"));
});

it('ships the package config defaults under the inpost key', function (): void {
    $defaults = require base_path('packages/coreshop-inpost/config/inpost.php');
    config(['inpost' => $defaults]);

    expect(config('inpost.register_handler'))->toBeTrue()
        ->and(config('inpost.sync.enabled'))->toBeTrue()
        ->and(config('inpost.sync.cron'))->toBe('0 3 * * *')
        ->and(config('inpost.points.api_url'))->toBe('https://api-pl-points.easypack24.net/v1/points')
        ->and(config('inpost.points.per_page'))->toBe(500)
        ->and(config('inpost.cod.enabled'))->toBeTrue()
        ->and((int) config('inpost.cod.max_amount'))->toBe(500000);
});

it('registers the picker component, the views and the translations', function (string $locale): void {
    app()->setLocale($locale);

    expect(Livewire::exists('inpost-locker-picker'))->toBeTrue()
        ->and(view()->exists('inpost::livewire.inpost-locker-picker'))->toBeTrue()
        ->and(__('inpost::messages.handler.label'))->toBe('Paczkomat')
        ->and(__('inpost::messages.picker.not_found'))->not->toBe('inpost::messages.picker.not_found');
})->with(['en', 'pl']);

it('provides the same translation keys in every shipped language', function (): void {
    $keys = static fn (string $locale): array => array_keys(Arr::dot(require base_path("packages/coreshop-inpost/resources/lang/{$locale}/messages.php")));

    expect($keys('pl'))->toBe($keys('en'));
});
