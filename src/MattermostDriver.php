<?php

declare(strict_types=1);

namespace YvesMariano\ConverseMattermost;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Drivers\KeysAccounts;
use Laravel\Converse\Contracts\Drivers\ReceivesWebhooks;
use Laravel\Converse\Contracts\Drivers\SupportsAddReactions;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteMessages;
use Laravel\Converse\Contracts\Drivers\SupportsDownloadAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsEditMessages;
use Laravel\Converse\Contracts\Drivers\SupportsFindUsers;
use Laravel\Converse\Contracts\Drivers\SupportsGetUsers;
use Laravel\Converse\Contracts\Drivers\SupportsOpenDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsRemoveReactions;
use Laravel\Converse\Contracts\Drivers\SupportsSendAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsSendEphemeralMessages;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateStatuses;
use Laravel\Converse\Drivers\Concerns\RetriesRateLimits;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Enums\ThreadStatus;
use Laravel\Converse\Exceptions\AttachmentException;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

class MattermostDriver extends Driver implements KeysAccounts, ReceivesWebhooks, SupportsAddReactions, SupportsDeleteMessages, SupportsDownloadAttachments, SupportsEditMessages, SupportsFindUsers, SupportsGetUsers, SupportsOpenDirectMessages, SupportsRemoveReactions, SupportsSendAttachments, SupportsSendEphemeralMessages, SupportsUpdateStatuses
{
    use RetriesRateLimits;

    public function verify(Request $request): bool
    {
        return WebhookSignature::isValid($request, $this->token('webhook_secret'));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message>
     */
    public function events(array $payload): iterable
    {
        if (($payload['event'] ?? null) !== 'posted' || ! is_string(data_get($payload, 'post.id'))) {
            return;
        }

        $text = (string) data_get($payload, 'post.text', '');
        $attachments = $this->attachments((array) data_get($payload, 'post.files', []));

        if ($text === '' && $attachments->isEmpty()) {
            return;
        }

        $thread = $this->thread($payload);

        yield Message::make(
            thread: $thread,
            text: $text,
            user: $this->user($payload),
            sentAt: CarbonImmutable::createFromTimestampMs((int) data_get($payload, 'post.create_at', 0)),
        )->withMention($this->isMention($payload))
            ->withDirectMessage($thread->isDirectMessage())
            ->withId((string) data_get($payload, 'post.id'))
            ->withEventId(isset($payload['id']) ? (string) $payload['id'] : null)
            ->withAttachments($attachments);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function thread(array $payload): Thread
    {
        $root = (string) data_get($payload, 'reply.root_id', '');

        return new Thread(
            $this->connection(),
            (string) data_get($payload, 'reply.channel_id', data_get($payload, 'post.channel_id', '')),
            $root === '' ? null : $root,
            directMessage: data_get($payload, 'channel.type') === 'D',
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function user(array $payload): User
    {
        $id = (string) data_get($payload, 'sender.id', '');
        $username = (string) data_get($payload, 'sender.username', '');

        return new User(
            id: $id,
            username: $username === '' ? null : $username,
            isBot: in_array(data_get($payload, 'post.props.from_bot'), [true, 'true'], true),
            isSelf: $id !== '' && $id === data_get($payload, 'account.id'),
        );
    }

    /**
     * The gateway only sends "thread" for threads the bot already takes part in,
     * so those replies are addressed to it even without an explicit mention.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function isMention(array $payload): bool
    {
        return in_array($payload['reason'] ?? null, ['mention', 'thread'], true);
    }

    /**
     * @param  array<int, mixed>  $files
     * @return Collection<int, Attachment>
     */
    protected function attachments(array $files): Collection
    {
        return collect($files)
            ->filter(fn (mixed $file): bool => is_array($file) && is_string($file['id'] ?? null) && $file['id'] !== '')
            ->map(function (array $file): Attachment {
                $mimeType = (string) (($file['mime_type'] ?? '') ?: Attachment::DEFAULT_MIME_TYPE);

                return new Attachment(
                    type: AttachmentType::fromMimeType($mimeType),
                    mimeType: $mimeType,
                    name: isset($file['name']) ? (string) $file['name'] : null,
                    size: isset($file['size']) ? (int) $file['size'] : null,
                    id: $file['id'],
                );
            })
            ->values();
    }

    public function downloadAttachment(Attachment $attachment, int $maxBytes, int $timeout): string
    {
        return $this->downloader()->fetch(
            $this->url('files/'.rawurlencode((string) $attachment->id())),
            ['Authorization' => 'Bearer '.$this->token('api_token')],
            $maxBytes,
            $timeout,
        );
    }

    public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        $post = $this->api('POST', 'posts', Arr::whereNotNull([
            'channel_id' => $thread->channel()->id(),
            'root_id' => $thread->id(),
            'message' => $this->text($content),
        ]));

        return new SentMessage($thread, (string) ($post['id'] ?? ''), $post);
    }

    public function editMessage(Thread $thread, string $messageId, Card|Markdown|string $content): SentMessage
    {
        $post = $this->api('PATCH', 'posts/'.rawurlencode($messageId), ['message' => $this->text($content)]);

        return new SentMessage($thread, $messageId, $post);
    }

    public function deleteMessage(Thread $thread, string $messageId): void
    {
        $this->api('DELETE', 'posts/'.rawurlencode($messageId));
    }

    /**
     * Mattermost does not check that the bot belongs to the channel, so this only
     * ever posts in the channel of a thread the bot received a message from.
     */
    public function sendEphemeralMessage(Thread $thread, Card|Markdown|string $content, User $to): SentMessage
    {
        $post = $this->api('POST', 'posts/ephemeral', Arr::whereNotNull([
            'user_id' => $to->id(),
            'channel_id' => $thread->channel()->id(),
            'root_id' => $thread->id(),
            'message' => $this->text($content),
        ]));

        return new SentMessage($thread, (string) ($post['id'] ?? ''), $post);
    }

    public function sendAttachment(Thread $thread, Attachment $attachment, Card|Markdown|string|null $caption = null): SentMessage
    {
        $file = $this->upload($thread, $attachment);

        // The gateway requires text on every post, so a file without a caption carries its name.
        $post = $this->api('POST', 'posts', Arr::whereNotNull([
            'channel_id' => $thread->channel()->id(),
            'root_id' => $thread->id(),
            'message' => $caption === null ? $attachment->label() : $this->text($caption),
            'file_ids' => [(string) ($file['id'] ?? '')],
        ]));

        return new SentMessage($thread, (string) ($post['id'] ?? ''), $post);
    }

    public function openDirectMessage(string $recipient): Thread
    {
        $channel = $this->api('POST', 'channels/direct', ['user_id' => $recipient]);

        return new Thread($this->connection(), (string) ($channel['id'] ?? ''), user: new User($recipient), directMessage: true);
    }

    public function getUser(string $id): ?User
    {
        return $this->lookUp('users/'.rawurlencode($id));
    }

    public function findUser(string $username): ?User
    {
        return $this->lookUp('users/username/'.rawurlencode(ltrim($username, '@')));
    }

    public function addReaction(Thread $thread, string $messageId, Emoji|string $emoji): void
    {
        $this->api('POST', 'posts/'.rawurlencode($messageId).'/reactions', ['emoji_name' => Emoji::shortcode($emoji)]);
    }

    public function removeReaction(Thread $thread, string $messageId, Emoji|string $emoji): void
    {
        $this->api('DELETE', 'posts/'.rawurlencode($messageId).'/reactions/'.rawurlencode(Emoji::shortcode($emoji)));
    }

    public function updateStatus(Thread $thread, ThreadStatus|string|null $status = null): void
    {
        // Mattermost has no custom status text, and "typing" expires by itself.
        if ($status === ThreadStatus::Idle) {
            return;
        }

        $this->api('POST', 'typing', Arr::whereNotNull([
            'channel_id' => $thread->channel()->id(),
            'parent_id' => $thread->id(),
        ]));
    }

    /**
     * Mattermost mentions people by username, so a string is taken as a username.
     */
    public function mention(User|string $user): Markdown
    {
        $username = $user instanceof User ? $user->username() ?? $user->id() : $user;

        return Markdown::make('@'.ltrim($username, '@'));
    }

    public function accountKey(User $user): ?string
    {
        return $user->isAnonymous() ? null : $user->id();
    }

    protected function lookUp(string $path): ?User
    {
        try {
            $found = $this->api('GET', $path);
        } catch (DriverRequestException $exception) {
            if ($exception->response()->notFound()) {
                return null;
            }

            throw $exception;
        }

        $name = (string) ($found['display_name'] ?? '');
        $username = (string) ($found['username'] ?? '');

        return new User(
            id: (string) ($found['id'] ?? ''),
            name: $name === '' ? null : $name,
            username: $username === '' ? null : $username,
            isBot: ($found['is_bot'] ?? false) === true,
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function upload(Thread $thread, Attachment $attachment): array
    {
        $query = http_build_query(['channel_id' => $thread->channel()->id(), 'filename' => $attachment->name() ?? $attachment->label()]);

        try {
            $response = Http::withToken($this->token('api_token'))
                ->timeout((int) config('converse.attachments.timeout', 30))
                ->setHandler($this->handler())
                ->withBody($this->contents($attachment), $attachment->mimeType())
                ->post($this->url('files?'.$query))
                ->throw();
        } catch (RequestException $requestException) {
            throw $this->rejected('POST', 'files', $requestException->response);
        }

        return (array) $response->json();
    }

    protected function contents(Attachment $attachment): string
    {
        if ($attachment->hasContents() || $attachment->isStored()) {
            return $attachment->contents();
        }

        $url = (string) $attachment->url();

        if (! Str::startsWith($url, 'https://')) {
            throw new AttachmentException('Mattermost attachments need contents, a stored file or an HTTPS URL.');
        }

        return $this->downloader()->fetch($url, [], (int) config('converse.attachments.max_bytes', 10485760), (int) config('converse.attachments.timeout', 30));
    }

    protected function text(Card|Markdown|string $content): string
    {
        return $content instanceof Card ? CardRenderer::render($content) : (string) $content;
    }

    protected function url(string $path): string
    {
        $url = $this->token('gateway_url');

        if ($url === '') {
            throw new DriverException("The Mattermost connection [{$this->connection()}] has no [gateway_url] configured.");
        }

        return Str::finish($url, '/').'v1/'.$path;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function api(string $method, string $path, array $payload = []): array
    {
        try {
            $response = Http::withToken($this->token('api_token'))
                ->timeout(static::API_TIMEOUT)
                ->setHandler($this->handler())
                ->retry(2, $this->rateLimitWait(...), $this->waitsOutRateLimit(...))
                ->send($method, $this->url($path), $payload === [] ? [] : ['json' => $payload])
                ->throw();
        } catch (RequestException $requestException) {
            throw $this->rejected($method, $path, $requestException->response);
        }

        return (array) $response->json();
    }

    protected function rejected(string $method, string $path, Response $response): DriverRequestException
    {
        return $this->requestFailed(sprintf(
            'Mattermost gateway call [%s %s] failed with status [%d] and error [%s].',
            $method,
            $path,
            $response->status(),
            (string) $response->json('error', 'unknown error'),
        ), $response);
    }

    protected function rateLimitDelay(Response $response): ?int
    {
        return $response->tooManyRequests() ? static::retryAfterHeader($response) ?? static::RATE_LIMIT_FALLBACK : null;
    }
}
