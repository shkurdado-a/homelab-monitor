<?php

use App\Models\Host;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

uses(RefreshDatabase::class);

it('prints a token once and stores only its hash', function () {
    Artisan::call('host:create', ['name' => 'pi', '--token-only' => true]);
    $token = trim(Artisan::output());

    $host = Host::query()->where('name', 'pi')->sole();
    expect($token)->toStartWith('hm_')
        ->and($host->token_hash)->toBe(hash('sha256', $token))
        ->and($host->token_hash)->not->toContain($token)
        ->and($host->last_seen_at)->toBeNull();
});

it('refuses a duplicate name', function () {
    Host::factory()->create(['name' => 'pi']);

    $this->artisan('host:create', ['name' => 'pi'])->assertFailed();

    expect(Host::query()->count())->toBe(1);
});

it('refuses a name that would not work as an identifier', function () {
    $this->artisan('host:create', ['name' => 'My Pi!'])->assertExitCode(2);

    expect(Host::query()->count())->toBe(0);
});
