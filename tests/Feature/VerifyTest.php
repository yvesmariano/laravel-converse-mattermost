<?php

declare(strict_types=1);
use Illuminate\Support\Facades\Date;

it('accepts a request signed by the gateway', function (): void {
    expect(driver()->verify(webhookRequest('{"a":1}', signatureHeaders('{"a":1}'))))->toBeTrue();
});

it('matches the signature of a known Standard Webhooks vector', function (): void {
    // Vector published in the Standard Webhooks reference libraries.
    config()->set('converse.connections.mattermost.webhook_secret', 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw');
    $this->travelTo(Date::createFromTimestamp(1614265330));

    expect(driver()->verify(webhookRequest('{"test": 2432232314}', [
        'webhook-id' => 'msg_p5jXN8AQM9LWM0D4loKWxJek',
        'webhook-timestamp' => '1614265330',
        'webhook-signature' => 'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=',
    ])))->toBeTrue();
});

it('accepts any matching signature in the header', function (): void {
    $headers = signatureHeaders('{}');
    $headers['webhook-signature'] = 'v1,b3RoZXI= '.$headers['webhook-signature'];

    expect(driver()->verify(webhookRequest('{}', $headers)))->toBeTrue();
});

it('rejects a changed body', function (): void {
    expect(driver()->verify(webhookRequest('{"a":2}', signatureHeaders('{"a":1}'))))->toBeFalse();
});

it('rejects stale and future timestamps', function (int $offset): void {
    $headers = signatureHeaders('{}', now()->getTimestamp() + $offset);

    expect(driver()->verify(webhookRequest('{}', $headers)))->toBeFalse();
})->with([-301, 301 + 5]);

it('rejects unsigned requests', function (): void {
    expect(driver()->verify(webhookRequest('{}', [])))->toBeFalse();
});

it('rejects everything when the secret is missing or malformed', function (?string $secret): void {
    config()->set('converse.connections.mattermost.webhook_secret', $secret);

    $headers = signatureHeaders('{}', secret: 'whsec_'.base64_encode(''));

    expect(driver()->verify(webhookRequest('{}', $headers)))->toBeFalse();
})->with([null, '', 'plain-secret', 'whsec_', 'whsec_c2hvcnQ=', 'whsec_***']);
