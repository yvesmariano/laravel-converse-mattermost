<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Laravel\Converse\Facades\Converse;
use YvesMariano\ConverseMattermost\MattermostDriver;
use YvesMariano\ConverseMattermost\Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

function driver(): MattermostDriver
{
    $driver = Converse::connection('mattermost');

    assert($driver instanceof MattermostDriver);

    return $driver;
}

/**
 * @param  array<string, mixed>  $overrides  Dot-notation keys to replace.
 * @return array<string, mixed>
 */
function postedPayload(array $overrides = []): array
{
    $payload = [
        'version' => 1,
        'id' => 'delivery-1',
        'event' => 'posted',
        'type' => 'posted',
        'timestamp' => 1765900000000,
        'account' => ['id' => 'bot1', 'username' => 'assistant'],
        'reason' => 'mention',
        'post' => [
            'id' => 'post1',
            'root_id' => '',
            'thread_id' => 'post1',
            'channel_id' => 'channel1',
            'user_id' => 'user1',
            'message' => '@assistant status?',
            'text' => 'status?',
            'type' => '',
            'create_at' => 1765900000123,
            'props' => [],
            'file_ids' => [],
            'files' => [],
        ],
        'channel' => ['id' => 'channel1', 'type' => 'O', 'name' => 'town-square', 'display_name' => 'Town Square', 'team_id' => 'team1'],
        'sender' => ['id' => 'user1', 'username' => 'maria'],
        'reply' => ['channel_id' => 'channel1', 'root_id' => 'post1'],
    ];

    foreach ($overrides as $key => $value) {
        data_set($payload, $key, $value);
    }

    return $payload;
}

/**
 * Signs like the gateway does (src/webhook.js), independently of the driver's code.
 *
 * @return array<string, string>
 */
function signatureHeaders(string $body, ?int $timestamp = null, string $secret = TestCase::SECRET): array
{
    $timestamp ??= now()->getTimestamp();
    $key = base64_decode(substr($secret, strlen('whsec_')));

    return [
        'webhook-id' => 'delivery-1',
        'webhook-timestamp' => (string) $timestamp,
        'webhook-signature' => 'v1,'.base64_encode(hash_hmac('sha256', "delivery-1.{$timestamp}.{$body}", $key, true)),
    ];
}

/**
 * @param  array<string, string>  $headers
 */
function webhookRequest(string $body, array $headers): Request
{
    $request = Request::create('/converse/support/mattermost', 'POST', content: $body);
    $request->headers->add($headers);

    return $request;
}
