<?php

declare(strict_types=1);

namespace YvesMariano\ConverseMattermost;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/** @see https://www.standardwebhooks.com */
class WebhookSignature
{
    protected const string SECRET_PREFIX = 'whsec_';

    protected const int MIN_KEY_BYTES = 24;

    protected const int TOLERANCE = 300;

    public static function isValid(Request $request, string $secret): bool
    {
        $key = static::key($secret);
        $id = (string) $request->header('webhook-id');
        $timestamp = (string) $request->header('webhook-timestamp');

        if ($key === null || $id === '' || ! ctype_digit($timestamp) || abs(Date::now()->getTimestamp() - (int) $timestamp) > static::TOLERANCE) {
            return false;
        }

        $expected = static::sign($key, $id, $timestamp, $request->getContent());

        // The header may carry several signatures while a secret is being rotated.
        return array_any(
            explode(' ', (string) $request->header('webhook-signature')),
            fn (string $signature): bool => hash_equals($expected, $signature),
        );
    }

    protected static function sign(string $key, string $id, string $timestamp, string $body): string
    {
        return 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $key, true));
    }

    protected static function key(string $secret): ?string
    {
        if (! Str::startsWith($secret, static::SECRET_PREFIX)) {
            return null;
        }

        $key = base64_decode(Str::after($secret, static::SECRET_PREFIX), true);

        return $key === false || strlen($key) < static::MIN_KEY_BYTES ? null : $key;
    }
}
