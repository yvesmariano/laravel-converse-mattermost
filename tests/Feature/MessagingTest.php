<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Attachment;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Table;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Enums\ThreadStatus;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Exceptions\RateLimitedException;
use Laravel\Converse\Markdown;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    Http::preventStrayRequests();

    $this->thread = new Thread('mattermost', 'channel1', 'post1');
});

function assertGatewayCall(string $method, string $path, array $body = []): void
{
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === $method
        && $request->url() === 'http://gateway.test:8080/v1/'.$path
        && $request->hasHeader('Authorization', 'Bearer api-token')
        && $request->data() === $body);
}

it('replies in the thread', function (): void {
    Http::fake(['*' => Http::response(['id' => 'reply1'], 201)]);

    $sent = driver()->sendMessage($this->thread, Markdown::make('**Hi**'));

    expect($sent->id())->toBe('reply1');
    assertGatewayCall('POST', 'posts', ['channel_id' => 'channel1', 'root_id' => 'post1', 'message' => '**Hi**']);
});

it('leaves the root out when the thread is the channel', function (): void {
    Http::fake(['*' => Http::response(['id' => 'reply1'], 201)]);

    driver()->sendMessage($this->thread->forChannel(), 'Hi');

    assertGatewayCall('POST', 'posts', ['channel_id' => 'channel1', 'message' => 'Hi']);
});

it('edits a message', function (): void {
    Http::fake(['*' => Http::response(['id' => 'reply1'])]);

    expect(driver()->editMessage($this->thread, 'reply1', 'Done')->id())->toBe('reply1');
    assertGatewayCall('PATCH', 'posts/reply1', ['message' => 'Done']);
});

it('adds and removes reactions', function (): void {
    Http::fake(['*' => Http::response(status: 204)]);

    driver()->addReaction($this->thread, 'post1', Emoji::Check);
    driver()->removeReaction($this->thread, 'post1', '+custom');

    Http::assertSentInOrder([
        fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'http://gateway.test:8080/v1/posts/post1/reactions'
            && $request->data() === ['emoji_name' => 'white_check_mark'],
        fn (Request $request): bool => $request->method() === 'DELETE'
            && $request->url() === 'http://gateway.test:8080/v1/posts/post1/reactions/%2Bcustom',
    ]);
});

it('shows typing', function (): void {
    Http::fake(['*' => Http::response(status: 204)]);

    driver()->updateStatus($this->thread, ThreadStatus::Thinking);
    driver()->updateStatus($this->thread, ThreadStatus::Idle);

    assertGatewayCall('POST', 'typing', ['channel_id' => 'channel1', 'parent_id' => 'post1']);
});

it('downloads attachments', function (): void {
    Http::fake(['*' => Http::response('bytes')]);

    $contents = driver()->downloadAttachment(new Attachment(AttachmentType::Document, id: 'file1'), 100, 5);

    expect($contents)->toBe('bytes');
    assertGatewayCall('GET', 'files/file1');
});

it('mentions people by username', function (User|string $user, string $expected): void {
    expect((string) driver()->mention($user))->toBe($expected);
})->with([
    'user' => [fn (): User => new User('user1', username: 'maria'), '@maria'],
    'string' => ['maria', '@maria'],
    'string with @' => ['@maria', '@maria'],
]);

it('keys accounts by user id', function (): void {
    expect(driver()->accountKey(new User('user1', username: 'maria')))->toBe('user1')
        ->and(driver()->accountKey(User::anonymous()))->toBeNull();
});

it('reports gateway errors', function (): void {
    Http::fake(['*' => Http::response(['error' => 'Invalid token'], 401)]);

    driver()->sendMessage($this->thread, 'Hi');
})->throws(DriverRequestException::class, 'Mattermost gateway call [POST posts] failed with status [401] and error [Invalid token].');

it('reports long rate limits for the queue to wait out', function (): void {
    Http::fake(['*' => Http::response(['error' => 'slow down'], 429, ['Retry-After' => '30'])]);

    expect(fn () => driver()->sendMessage($this->thread, 'Hi'))
        ->toThrow(fn (RateLimitedException $exception) => expect($exception->retryAfter())->toBe(30));

    Http::assertSentCount(1);
});

it('requires a gateway URL', function (): void {
    config()->set('converse.connections.mattermost.gateway_url', null);

    driver()->sendMessage($this->thread, 'Hi');
})->throws(DriverException::class, '[gateway_url]');

it('renders cards as Markdown without notifying anyone', function (): void {
    Http::fake(['*' => Http::response(['id' => 'reply1'], 201)]);

    $card = Card::make('Deploy')->withChildren(
        Text::make("Ask @channel, not a@b.com or `@here`\n```\n@all\n```"),
        Fields::make(Field::make('Status', 'ok')),
        Table::make()->withHeaders(['A', 'B'])->row(['1|2', "x\ny"]),
        Actions::make(Button::make('approve')->withLabel('Approve')),
    );

    driver()->sendMessage($this->thread, $card);

    assertGatewayCall('POST', 'posts', ['channel_id' => 'channel1', 'root_id' => 'post1', 'message' => implode("\n\n", [
        '**Deploy**',
        "Ask @\u{200B}channel, not a@b.com or `@here`\n```\n@all\n```",
        '- **Status:** ok',
        "| A | B |\n| --- | --- |\n| 1\\|2 | x y |",
        '- **Approve**',
    ])]);
});
