<?php

namespace App\Providers;

use App\Channels\Channel;
use App\Channels\LogChannel;
use App\Channels\TelegramChannel;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(Channel::class, fn () => match (config('notifier.channel')) {
            'telegram' => new TelegramChannel,
            'log' => new LogChannel,
            default => throw new InvalidArgumentException('NOTIFIER_CHANNEL must be "telegram" or "log".'),
        });
    }

    public function boot(): void
    {
        //
    }
}
