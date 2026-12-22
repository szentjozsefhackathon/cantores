<?php

use App\Models\User;
use App\Support\CloudflareNetwork;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::get('/_test/client-ip', fn (Request $request): string => (string) $request->ip());
});

it('finds the visitor behind Cloudflare and Traefik, past whatever the client claimed', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.2'])
        ->withHeader('X-Forwarded-For', '203.0.113.9, 89.134.158.250, 104.23.162.74')
        ->get('/_test/client-ip')
        ->assertSee('89.134.158.250');
});

it('does not believe a forwarded address from a source that is not a proxy', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '89.134.158.250'])
        ->withHeader('X-Forwarded-For', '203.0.113.9')
        ->get('/_test/client-ip')
        ->assertSee('89.134.158.250');
});

it('gives Traefik the same Cloudflare ranges Laravel trusts', function () {
    $compose = (string) file_get_contents(base_path('docker-compose.prod.yml'));
    preg_match('/forwardedHeaders\.trustedIPs=(\S+)/', $compose, $match);

    expect(explode(',', $match[1] ?? ''))->toBe(CloudflareNetwork::EDGE_RANGES);
});

it('has Traefik turn away everyone outside those ranges', function () {
    $compose = (string) file_get_contents(base_path('docker-compose.prod.yml'));
    preg_match('/sourceRange:\n((?:\s+- "\S+"\n)+)/', $compose, $block);
    preg_match_all('/"(\S+)"/', $block[1] ?? '', $ranges);

    expect($ranges[1])->toBe(CloudflareNetwork::EDGE_RANGES)
        ->and($compose)->toContain('--entrypoints.websecure.http.middlewares=cloudflare-only@file');
});

it('does not let a visitor choose where a password reset link points', function (string $header, string $value) {
    Notification::fake();
    $user = User::factory()->create();

    $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.2'])
        ->withHeader($header, $value)
        ->post(route('password.email'), ['email' => $user->email])
        ->assertSessionHasNoErrors();

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
        $link = $notification->toMail($user)->actionUrl;

        expect($link)->toStartWith(rtrim(config('app.url'), '/').'/reset-password/')
            ->not->toContain('evil.example');

        return true;
    });
})->with([
    'prefix' => ['X-Forwarded-Prefix', '@evil.example'],
    'host' => ['X-Forwarded-Host', 'evil.example'],
]);

it('still learns from the proxy that the visitor came over https', function () {
    Route::get('/_test/secure', fn (Request $request): string => $request->isSecure() ? 'secure' : 'plain');

    $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.2'])
        ->withHeader('X-Forwarded-Proto', 'https')
        ->get('/_test/secure')
        ->assertSee('secure');
});
