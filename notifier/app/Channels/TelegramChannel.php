<?php

namespace App\Channels;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class TelegramChannel implements Channel
{
    public function name(): string
    {
        return 'telegram';
    }

    public function send(string $html): void
    {
        $token = (string) config('notifier.telegram.bot_token');
        $chatId = (string) config('notifier.telegram.chat_id');

        if ($token === '' || $chatId === '') {
            throw new DeliveryFailed('TELEGRAM_BOT_TOKEN and TELEGRAM_CHAT_ID must be set.');
        }

        try {
            $response = Http::baseUrl(config()->string('notifier.telegram.base_url'))
                ->timeout(config()->integer('notifier.telegram.timeout_sec'))
                ->asJson()
                ->post("/bot{$token}/sendMessage", [
                    'chat_id' => $chatId,
                    'text' => $html,
                    'parse_mode' => 'HTML',
                    'link_preview_options' => ['is_disabled' => true],
                ]);
        } catch (ConnectionException $e) {
            // Never include the request URL in an error: it contains the token.
            throw new DeliveryFailed('Telegram is unreachable: '.$this->redact($e->getMessage(), $token));
        }

        if ($response->successful() && $response->json('ok') === true) {
            return;
        }

        // 429 carries "parameters.retry_after": Telegram's flood control.
        $retryAfter = $response->json('parameters.retry_after');

        throw new DeliveryFailed(
            sprintf('Telegram answered %d: %s', $response->status(), $response->json('description') ?? 'no description'),
            is_numeric($retryAfter) ? (int) $retryAfter : null,
        );
    }

    private function redact(string $message, string $token): string
    {
        return str_replace($token, '<token>', $message);
    }
}
