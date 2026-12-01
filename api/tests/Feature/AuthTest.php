<?php

use App\Models\Host;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create(['email' => 'owner@example.com', 'password' => 'correct horse']);
});

/** The dashboard's requests carry its origin; that is what makes them stateful. */
function fromDashboard(): array
{
    return ['Origin' => 'http://localhost:8080'];
}

it('logs in from the dashboard and keeps the session', function () {
    $this->postJson('/api/v1/login', ['email' => 'owner@example.com', 'password' => 'correct horse'], fromDashboard())
        ->assertOk()
        ->assertJsonPath('data.email', 'owner@example.com')
        ->assertJsonMissingPath('data.password');

    $this->getJson('/api/v1/me', fromDashboard())->assertOk()->assertJsonPath('data.id', $this->user->id);
});

it('rejects a wrong password without saying which part was wrong', function () {
    $this->postJson('/api/v1/login', ['email' => 'owner@example.com', 'password' => 'nope'], fromDashboard())
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', 'The email or password is incorrect.');

    $this->postJson('/api/v1/login', ['email' => 'nobody@example.com', 'password' => 'nope'], fromDashboard())
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', 'The email or password is incorrect.');
});

it('refuses a login that has no session to live in', function () {
    $this->postJson('/api/v1/login', ['email' => 'owner@example.com', 'password' => 'correct horse'])
        ->assertStatus(400);
});

it('limits password guessing', function () {
    foreach (range(1, 5) as $ignored) {
        $this->postJson('/api/v1/login', ['email' => 'owner@example.com', 'password' => 'nope'], fromDashboard())->assertUnprocessable();
    }

    $this->postJson('/api/v1/login', ['email' => 'owner@example.com', 'password' => 'correct horse'], fromDashboard())
        ->assertTooManyRequests();
});

it('logs out', function () {
    $this->postJson('/api/v1/login', ['email' => 'owner@example.com', 'password' => 'correct horse'], fromDashboard())->assertOk();

    $this->postJson('/api/v1/logout', [], fromDashboard())->assertNoContent();

    $this->assertGuest('web');
});

it('requires a login for everything the dashboard reads', function (string $method, string $uri) {
    $this->json($method, $uri)->assertUnauthorized();
})->with([
    ['GET', '/api/v1/me'],
    ['GET', '/api/v1/summary'],
    ['GET', '/api/v1/hosts'],
    ['GET', '/api/v1/hosts/1'],
    ['GET', '/api/v1/hosts/1/metrics?metric=cpu.usage_pct'],
    ['GET', '/api/v1/alerts'],
    ['GET', '/api/v1/alert-rules'],
    ['POST', '/api/v1/alert-rules'],
    ['DELETE', '/api/v1/alert-rules/1'],
]);

it('does not accept an agent token as a dashboard login', function () {
    $token = Host::generateToken();
    Host::factory()->withToken($token)->create();

    $this->withToken($token)->getJson('/api/v1/hosts')->assertUnauthorized();
});

it('serves the CSRF cookie under /api', function () {
    $this->get('/api/v1/csrf-cookie', fromDashboard())->assertNoContent()->assertCookie('XSRF-TOKEN');
});

it('creates the account from ADMIN_EMAIL once and leaves it alone afterwards', function () {
    config(['monitor.admin' => ['email' => 'admin@example.com', 'password' => 'first']]);
    $this->artisan('user:create')->assertSuccessful();

    config(['monitor.admin.password' => 'second']);
    $this->artisan('user:create')->assertSuccessful();

    $admin = User::query()->where('email', 'admin@example.com')->sole();
    expect(Hash::check('first', $admin->password))->toBeTrue();
});

it('generates a password when none is given and can reset one', function () {
    $this->artisan('user:create', ['email' => 'new@example.com'])
        ->expectsOutputToContain('Password (shown once)')
        ->assertSuccessful();

    $this->artisan('user:create', ['email' => 'new@example.com', '--password' => 'changed', '--reset' => true])->assertSuccessful();

    expect(Hash::check('changed', User::query()->where('email', 'new@example.com')->sole()->password))->toBeTrue();
});

it('does nothing when no account is configured', function () {
    config(['monitor.admin' => ['email' => null, 'password' => null]]);

    $this->artisan('user:create')->assertSuccessful();

    expect(User::query()->count())->toBe(1);
});
