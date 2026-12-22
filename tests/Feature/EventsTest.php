<?php

declare(strict_types=1);

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Enums\AttachmentType;

function message(array $overrides = []): ?Message
{
    return collect(driver()->events(postedPayload($overrides)))->first();
}

it('turns a mention into a message', function (): void {
    $message = message();

    expect($message->text())->toBe('status?')
        ->and($message->id())->toBe('post1')
        ->and($message->eventId())->toBe('delivery-1')
        ->and($message->isMention())->toBeTrue()
        ->and($message->isDirectMessage())->toBeFalse()
        ->and($message->sentAt()->format('U.v'))->toBe('1765900000.123')
        ->and($message->thread()->connection())->toBe('mattermost')
        ->and($message->thread()->channel()->id())->toBe('channel1')
        ->and($message->thread()->id())->toBe('post1')
        ->and($message->user()->id())->toBe('user1')
        ->and($message->user()->username())->toBe('maria')
        ->and($message->user()->isBot())->toBeFalse()
        ->and($message->user()->isSelf())->toBeFalse();
});

it('recognizes direct messages', function (): void {
    $message = message(['reason' => 'direct', 'channel.type' => 'D']);

    expect($message->isDirectMessage())->toBeTrue()
        ->and($message->thread()->isDirectMessage())->toBeTrue()
        ->and($message->isMention())->toBeFalse();
});

it('treats replies in followed threads as addressed to the bot', function (): void {
    expect(message(['reason' => 'thread'])->isMention())->toBeTrue();
});

it('does not treat unaddressed messages as mentions', function (): void {
    expect(message(['reason' => 'message'])->isMention())->toBeFalse();
});

it('uses the whole channel as the thread when the gateway does not reply in threads', function (): void {
    expect(message(['reply.root_id' => ''])->thread()->id())->toBeNull();
});

it('flags bots and the account itself', function (): void {
    expect(message(['post.props' => ['from_bot' => 'true']])->user()->isBot())->toBeTrue()
        ->and(message(['sender.id' => 'bot1'])->user()->isSelf())->toBeTrue();
});

it('maps files to attachments, even without text', function (): void {
    $message = message(['post.text' => '', 'post.files' => [
        ['id' => 'file1', 'name' => 'error.png', 'extension' => 'png', 'mime_type' => 'image/png', 'size' => 2048],
    ]]);

    $attachment = $message->attachments()->sole();

    expect($attachment->id())->toBe('file1')
        ->and($attachment->name())->toBe('error.png')
        ->and($attachment->type())->toBe(AttachmentType::Image)
        ->and($attachment->size())->toBe(2048);
});

it('ignores empty messages and other events', function (array $overrides): void {
    expect(message($overrides))->toBeNull();
})->with([
    'empty text' => [['post.text' => '']],
    'other event' => [['event' => 'reaction_added']],
    'no post id' => [['post.id' => null]],
]);
