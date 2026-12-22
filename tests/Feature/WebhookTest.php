<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\HandlesMentions;
use Laravel\Converse\Facades\Converse;

class EchoHandler implements HandlesMentions
{
    public function handleMention(Message $message): void
    {
        $message->thread()->send('Echo: '.$message->text());
    }
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    Http::fake(['gateway.test:8080/*' => Http::response(['id' => 'reply1'], 201)]);

    Converse::bot('support', EchoHandler::class)->connection('mattermost');
});

function deliver(array $payload, array $headers = []): TestResponse
{
    $body = json_encode($payload, JSON_THROW_ON_ERROR);

    return test()->call('POST', '/converse/support/mattermost', server: collect([...signatureHeaders($body), ...$headers])
        ->mapWithKeys(fn (string $value, string $name): array => ['HTTP_'.strtoupper(str_replace('-', '_', $name)) => $value])
        ->put('CONTENT_TYPE', 'application/json')
        ->all(), content: $body);
}

it('answers a delivery from the gateway in the thread', function (): void {
    deliver(postedPayload())->assertNoContent();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://gateway.test:8080/v1/posts'
        && $request->data() === ['channel_id' => 'channel1', 'root_id' => 'post1', 'message' => 'Echo: status?']);
});

it('answers a retried delivery only once', function (): void {
    deliver(postedPayload())->assertNoContent();
    deliver(postedPayload())->assertNoContent();

    Http::assertSentCount(1);
});

it('refuses a delivery with a bad signature', function (): void {
    deliver(postedPayload(), ['webhook-signature' => 'v1,bad'])->assertNotFound();

    Http::assertNothingSent();
});
