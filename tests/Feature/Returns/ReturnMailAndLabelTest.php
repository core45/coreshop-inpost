<?php

declare(strict_types=1);

use App\Models\Seo404Error;
use Carbon\CarbonImmutable;
use Core45\InPost\Listeners\MailReturnInstructions;
use Core45\InPost\Notifications\ReturnCreatedNotification;
use Core45\InPost\Returns\InPostReturns;
use Core45\InPost\Tests\Feature\Returns\ReturnsTesting;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Events\ShipmentCreated;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\ShipmentService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

beforeEach(function (): void {
    $this->travelTo('2026-11-29 10:00:00');
    Notification::fake();
    ReturnsTesting::configure();
});

function fakeReturnsApi(bool $dropOffCode = true): void
{
    Http::fake([
        ReturnsTesting::tokenUrl() => Http::response(ReturnsTesting::tokenBody()),
        ReturnsTesting::shipmentsUrl() => Http::response(ReturnsTesting::createdBody($dropOffCode), 201),
        ReturnsTesting::labelUrl() => Http::response('%PDF-return-label', 200, ['Content-Type' => 'application/pdf']),
    ]);
}

/**
 * Everything the customer reads: subject, lines and the button link.
 */
function mailText(MailMessage $mail): string
{
    return implode("\n", [$mail->subject, ...$mail->introLines, (string) $mail->actionText, (string) $mail->actionUrl, ...$mail->outroLines]);
}

it('mails the customer the drop-off code and the expiry once, queued and without secrets', function (): void {
    fakeReturnsApi();
    $original = ReturnsTesting::delivered();

    $return = app(ShipmentService::class)->createReturn($original);

    $sent = null;
    Notification::assertSentOnDemand(ReturnCreatedNotification::class, function (ReturnCreatedNotification $notification, array $channels, AnonymousNotifiable $notifiable) use (&$sent): bool {
        $sent = $notification;

        return $channels === ['mail'] && array_key_exists('anna@example.com', $notifiable->routes['mail']);
    });
    Notification::assertSentOnDemandTimes(ReturnCreatedNotification::class, 1);

    $text = mailText($sent->toMail(new AnonymousNotifiable));
    expect($sent)->toBeInstanceOf(ShouldQueue::class)
        ->and($text)->toContain(ReturnsTesting::DROP_OFF_CODE)
        ->toContain(ReturnsTesting::TRACKING_NUMBER)
        ->toContain('13.12.2026')
        ->toContain((string) $original->order->uuid)
        ->not->toContain(ReturnsTesting::CLIENT_SECRET)
        ->not->toContain(ReturnsTesting::TOKEN)
        ->not->toContain('/label');

    // A repeated ShipmentCreated sends nothing more.
    event(new ShipmentCreated($return->fresh()));
    Notification::assertSentOnDemandTimes(ReturnCreatedNotification::class, 1);
});

it('mails a signed label link, never InPost\'s own label URL, in the order\'s language', function (): void {
    config(['inpost.returns.drop_off_code' => false]);
    fakeReturnsApi(dropOffCode: false);
    $original = ReturnsTesting::delivered();
    $original->order->forceFill(['locale' => 'pl'])->save();

    app(ShipmentService::class)->createReturn($original->fresh());

    $sent = null;
    Notification::assertSentOnDemand(ReturnCreatedNotification::class, function (ReturnCreatedNotification $notification) use (&$sent): bool {
        $sent = $notification;

        return true;
    });

    expect($sent->locale)->toBe('pl');
    app()->setLocale('pl');
    $mail = $sent->toMail(new AnonymousNotifiable);

    expect($mail->subject)->toBe(__('inpost::returns.mail.subject', ['order' => $original->order->uuid], 'pl'))
        ->and($mail->subject)->toContain('Zwrot')
        ->and(mailText($mail))->not->toContain('secret-label-token')->not->toContain(ReturnsTesting::RAW_LABEL_URL)
        ->and($mail->actionUrl)->toStartWith(route(InPostReturns::LABEL_ROUTE, ['shipment' => $sent->return->id]))
        ->toContain('signature=')->toContain('expires=');
});

it('streams the label behind the signed link with no-store, and refuses unsigned, altered or expired links', function (): void {
    config(['inpost.returns.drop_off_code' => false]);
    fakeReturnsApi(dropOffCode: false);
    $return = app(ShipmentService::class)->createReturn(ReturnsTesting::delivered());
    $link = InPostReturns::labelLink($return);

    $response = $this->get($link);

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->getContent())->toBe('%PDF-return-label')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Content-Disposition'))->toContain('attachment')->toContain('inpost-return-'.ReturnsTesting::TRACKING_NUMBER.'.pdf');
    Http::assertSent(fn (Request $request): bool => $request->url() === ReturnsTesting::labelUrl());

    $this->get(route(InPostReturns::LABEL_ROUTE, ['shipment' => $return->id]))->assertForbidden();
    $this->get(str_replace('/'.$return->id.'/', '/'.($return->id + 1).'/', $link))->assertForbidden();

    $this->travelTo($return->created_at->addDays(InPostReturns::MAX_LABEL_LINK_DAYS + 1));
    $this->get($link)->assertForbidden();
});

it('answers 410 Gone, never a logged 404, to a validly signed link that cannot be served', function (): void {
    fakeReturnsApi();
    $outbound = ReturnsTesting::delivered();

    $this->get(URL::temporarySignedRoute(InPostReturns::LABEL_ROUTE, now()->addDay(), ['shipment' => $outbound->id]))->assertGone();
    $this->get(URL::temporarySignedRoute(InPostReturns::LABEL_ROUTE, now()->addDay(), ['shipment' => 999999]))->assertGone();

    $return = Shipment::factory()->for($outbound->order)->create(['handler' => 'other_carrier', 'is_return' => true, 'tracking_number' => 'X1']);
    $this->get(URL::temporarySignedRoute(InPostReturns::LABEL_ROUTE, now()->addDay(), ['shipment' => $return->id]))->assertGone();

    $cancelled = Shipment::factory()->for($outbound->order)->create(['handler' => $outbound->handler, 'is_return' => true, 'tracking_number' => ReturnsTesting::TRACKING_NUMBER, 'status' => ShipmentStatus::Cancelled]);
    $this->get(URL::temporarySignedRoute(InPostReturns::LABEL_ROUTE, now()->addDay(), ['shipment' => $cancelled->id]))->assertGone();

    expect(Seo404Error::query()->count())->toBe(0);
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/label'));
});

it('serves the label as a PDF whatever Content-Type InPost sends', function (): void {
    config(['inpost.returns.drop_off_code' => false]);
    Http::fake([
        ReturnsTesting::tokenUrl() => Http::response(ReturnsTesting::tokenBody()),
        ReturnsTesting::shipmentsUrl() => Http::response(ReturnsTesting::createdBody(dropOffCode: false), 201),
        ReturnsTesting::labelUrl() => Http::response('<script>alert(1)</script>', 200, ['Content-Type' => 'text/html']),
    ]);
    $return = app(ShipmentService::class)->createReturn(ReturnsTesting::delivered());

    $this->get(InPostReturns::labelLink($return))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect(app(ShipmentService::class)->label($return)->mimeType)->toBe('application/pdf');
});

it('sets the notified flag only once the mail is queued, so a failed push is tried again', function (): void {
    Http::fake([
        ReturnsTesting::tokenUrl() => Http::response(ReturnsTesting::tokenBody()),
        ReturnsTesting::shipmentsUrl() => Http::response(ReturnsTesting::createdBody(), 201),
    ]);
    Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('queue down'));

    $return = app(ShipmentService::class)->createReturn(ReturnsTesting::delivered());

    expect($return->fresh()->meta)->not->toHaveKey(MailReturnInstructions::NOTIFIED_AT);

    Notification::fake();
    expect(app(MailReturnInstructions::class)->send($return->fresh()))->toBeTrue()
        ->and(app(MailReturnInstructions::class)->send($return->fresh()))->toBeFalse()
        ->and($return->fresh()->meta)->toHaveKey(MailReturnInstructions::NOTIFIED_AT);
    Notification::assertSentOnDemandTimes(ReturnCreatedNotification::class, 1);
});

it('keeps the signed link valid until the return expires', function (): void {
    fakeReturnsApi();
    $return = app(ShipmentService::class)->createReturn(ReturnsTesting::delivered());

    parse_str((string) parse_url(InPostReturns::labelLink($return), PHP_URL_QUERY), $query);

    expect((int) $query['expires'])->toBe(CarbonImmutable::parse('2026-12-13T10:00:00Z')->getTimestamp());
});
