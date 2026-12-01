<?php

namespace App\Console\Commands;

use App\Models\Host;
use Illuminate\Console\Command;

class HostCreate extends Command
{
    protected $signature = 'host:create
        {name : Unique host name, e.g. pi}
        {--token-only : Print only the token, for use in scripts}';

    protected $description = 'Register a host and print its agent token (shown once)';

    public function handle(): int
    {
        $name = (string) $this->argument('name');

        if (preg_match('/^[a-z0-9][a-z0-9._-]{0,62}$/', $name) !== 1) {
            $this->error('The name must be lowercase letters, digits, dots, dashes or underscores (max 63 characters).');

            return self::INVALID;
        }

        if (Host::query()->where('name', $name)->exists()) {
            $this->error("Host \"{$name}\" already exists.");

            return self::FAILURE;
        }

        $token = Host::generateToken();
        Host::query()->create(['name' => $name, 'token_hash' => Host::hashToken($token)]);

        if ($this->option('token-only')) {
            $this->line($token);

            return self::SUCCESS;
        }

        $this->info("Host \"{$name}\" created.");
        $this->line('Agent token (stored only as a hash, it cannot be shown again):');
        $this->newLine();
        $this->line("  {$token}");
        $this->newLine();

        return self::SUCCESS;
    }
}
