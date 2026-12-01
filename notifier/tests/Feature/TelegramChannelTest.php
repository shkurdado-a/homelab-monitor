<?php

use App\Channels\DeliveryFailed;
use App\Channels\TelegramChannel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
});

it('posts the message to the Bot API', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);

    (new TelegramChannel)->send('<b>Host down: pi</b>');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.telegram.org/bot123456:test-token/sendMessage'
        && $request['chat_id'] === '42'
        && $request['text'] === '<b>Host down: pi</b>'
        && $request['parse_mode'] === 'HTML');
});

it('fails with the description Telegram gives', function () {
    Http::fake(['*' => Http::response(['ok' => false, 'error_code' => 401, 'description' => 'Unauthorized'], 401)]);

    expect(fn () => (new TelegramChannel)->send('x'))
        ->toThrow(DeliveryFailed::class, 'Telegram answered 401: Unauthorized');
});

it('exposes retry_after when Telegram rate-limits the bot', function () {
    Http::fake(['*' => Http::response([
        'ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests: retry after 17',
        'parameters' => ['retry_after' => 17],
    ], 429)]);

    try {
        (new TelegramChannel)->send('x');
        $this->fail('Expected DeliveryFailed.');
    } catch (DeliveryFailed $e) {
        expect($e->retryAfterSec)->toBe(17);
    }
});

it('does not leak the bot token when the connection fails', function () {
    Http::fake(fn () => throw new ConnectionException(
        'cURL error 28: timed out for https://api.telegram.org/bot123456:test-token/sendMessage'
    ));

    try {
        (new TelegramChannel)->send('x');
        $this->fail('Expected DeliveryFailed.');
    } catch (DeliveryFailed $e) {
        expect($e->getMessage())->toContain('Telegram is unreachable')
            ->and($e->getMessage())->not->toContain('123456:test-token');
    }
});

it('refuses to send without credentials', function () {
    config(['notifier.telegram.chat_id' => null]);

    expect(fn () => (new TelegramChannel)->send('x'))->toThrow(DeliveryFailed::class);
    Http::assertNothingSent();
});
