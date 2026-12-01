<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class UserCreate extends Command
{
    protected $signature = 'user:create
        {email? : Defaults to ADMIN_EMAIL}
        {--password= : Defaults to ADMIN_PASSWORD; generated and printed when neither is set}
        {--reset : Set the password of an account that already exists}';

    protected $description = 'Create a dashboard account';

    public function handle(): int
    {
        $email = $this->argument('email') ?? config('monitor.admin.email');
        $fromConfig = $this->argument('email') === null;

        if (! is_string($email) || $email === '') {
            $this->line('ADMIN_EMAIL is not set: no dashboard account created. Run: php artisan user:create you@example.com');

            return self::SUCCESS;
        }

        if (Validator::make(['email' => $email], ['email' => 'email'])->fails()) {
            $this->error("\"{$email}\" is not an email address.");

            return self::INVALID;
        }

        $user = User::query()->where('email', $email)->first();

        if ($user !== null && ! $this->option('reset')) {
            $this->line("Account {$email} already exists; left unchanged (use --reset to set a new password).");

            return self::SUCCESS;
        }

        $password = $this->option('password') ?? ($fromConfig ? config('monitor.admin.password') : null);
        $generated = ! is_string($password) || $password === '';
        if ($generated) {
            $password = Str::password(20, symbols: false);
        }

        User::query()->updateOrCreate(
            ['email' => $email],
            ['name' => $user->name ?? Str::before($email, '@'), 'password' => $password],
        );

        $this->info($user === null ? "Account {$email} created." : "Password of {$email} changed.");
        if ($generated) {
            $this->line("Password (shown once): {$password}");
        }

        return self::SUCCESS;
    }
}
