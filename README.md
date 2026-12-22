# Laravel Converse Mattermost

A [Mattermost](https://mattermost.com) driver for [Laravel Converse](https://laravel.com/php/docs/converse).

It does not talk to Mattermost directly. [Mattermost Message Gateway](https://github.com/yvesmariano/mattermost-message-gateway) listens to the Mattermost WebSocket and delivers signed webhooks, and the driver replies through the gateway's HTTP API. That covers public and private channels, threads and direct messages, and the Mattermost token stays in the gateway.

```
Mattermost ──WebSocket──▶ Gateway ──signed webhook──▶ Laravel Converse
Mattermost ◀────REST───── Gateway ◀────/v1 API─────── this driver
```

## Requirements

- PHP 8.4+, Laravel 13.38+, Laravel Converse 1.1+
- A running Mattermost Message Gateway with its HTTP API enabled

## Installation

The package is not on Packagist yet. Add it as a path repository in your application's `composer.json`:

```json
"repositories": [
    { "type": "path", "url": "../laravel-converse-mattermost" }
]
```

```bash
composer require yvesmariano/laravel-converse-mattermost:@dev
```

Add the connection to `config/converse.php`:

```php
'connections' => [
    'mattermost' => [
        'driver' => 'mattermost',
        'gateway_url' => env('MATTERMOST_GATEWAY_URL'),
        'api_token' => env('MATTERMOST_GATEWAY_TOKEN'),
        'webhook_secret' => env('MATTERMOST_WEBHOOK_SECRET'),
    ],
],
```

Then register your bot on it:

```php
Converse::agent('support', SupportAgent::class)->connection('mattermost');
```

## Gateway configuration

```bash
WEBHOOK_URL=https://your-app.com/converse/support/mattermost   # /converse/{bot}/{connection}
WEBHOOK_SECRET=whsec_...                                       # same as MATTERMOST_WEBHOOK_SECRET
HTTP_PORT=8080
API_TOKEN=...                                                  # same as MATTERMOST_GATEWAY_TOKEN

# Optional: react with 👀 when a message is accepted
ACK_REACTION=eyes
ACK_MODE=no_reply
```

`WEBHOOK_SECRET` is required: the driver rejects unsigned deliveries. `ACK_MODE=no_reply` is needed for the reaction because Converse answers webhooks with `204`, not `202`.

Converse handles messages on your queue, so a queue worker must be running.

## What is supported

| Feature | |
|---|---|
| Mentions, direct messages, threads | Yes |
| Sending, editing and deleting messages | Yes |
| Ephemeral messages | Yes, see [Ephemeral messages](#ephemeral-messages) |
| Opening direct messages | Yes |
| Looking up users by id or username | Yes. The gateway never passes on email addresses. |
| Adding and removing reactions | Yes |
| Typing indicator | Yes. Mattermost has no custom status text. |
| Receiving and sending attachments | Yes |
| Linked accounts | Yes, keyed by Mattermost user id |
| Cards | Rendered as Markdown |
| Buttons, selects, approvals | Shown as text, not clickable. Approvals are answered by replying `yes` or `no`. |
| Incoming reactions, edits and deletions | Not yet. Other events listed in `FORWARD_EVENTS` are ignored. |

Sending, deleting, ephemeral messages, direct messages and user lookup need the gateway routes added for [gateway issue #1](https://github.com/yvesmariano/mattermost-message-gateway/issues/1).

## Ephemeral messages

Mattermost requires the system-wide `create_post_ephemeral` permission, which no role has by default. Grant it to a role only the bot's account holds, not to every user: granting it to `system_user` lets anyone create ephemeral posts through the Mattermost API.

Mattermost does not check that the bot belongs to the channel of an ephemeral post. The driver always posts it in the channel and thread of a `Thread` it was given, so only send ephemeral messages to threads that came from an incoming message, where the bot takes part.

An ephemeral message is not stored by Mattermost: it disappears when the user reloads, and it cannot be edited or deleted.

## Behavior to know about

- **Followed threads:** the gateway also forwards replies without a mention in threads the bot takes part in. The driver treats them as mentions, so the bot answers. Set `FOLLOW_THREADS=false` in the gateway to turn this off.
- **Conversations:** with the gateway's default `REPLY_IN_THREAD=true`, each top-level message starts its own conversation, direct messages included. With `false`, top-level messages in a channel share one.
- **Attachments without a caption:** the gateway requires text on every post, so the file name is used as the message.
- **Mentions:** Mattermost mentions people by username, so `mention('maria')` expects a username, not a user id.
- **`@channel`, `@all` and `@here`:** cards neutralize mentions in their text, but normal messages, including agent answers, are sent as they are. Remove the bot's permission to use channel mentions in Mattermost if it should never notify everyone.

## Development

```bash
composer install
composer test   # Pint, PHPStan and Pest
```

## License

[MIT](LICENSE)
