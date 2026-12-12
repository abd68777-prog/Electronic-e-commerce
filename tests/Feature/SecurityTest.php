<?php

use App\Models\User;
use App\Support\Origin;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    $this->withHeader('Accept-Language', '');
});

describe('login', function () {
    it('limits each address to 10 login attempts a minute across accounts', function (string $route) {
        foreach (range(1, 10) as $i) {
            $this->postJson(route($route), ['email' => "user{$i}@example.com", 'password' => 'guess-1234'])->assertUnprocessable();
        }

        $this->postJson(route($route), ['email' => 'user11@example.com', 'password' => 'guess-1234'])
            ->assertTooManyRequests()
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS')
            ->assertHeader('Retry-After');
    })->with(['store.auth.login', 'admin.auth.login']);

    it('checks a password even for an unknown email, so timing does not reveal accounts', function (string $route) {
        $spy = Hash::spy();

        $this->postJson(route($route), ['email' => 'nobody@example.com', 'password' => 'guess-1234'])->assertUnprocessable();

        $spy->shouldHaveReceived('check')->once();
    })->with(['store.auth.login', 'admin.auth.login']);

    it('refuses an admin account on the store login and a store account on the panel login', function () {
        $this->postJson(route('store.auth.login'), ['email' => User::factory()->staff()->create()->email, 'password' => 'password'])->assertUnprocessable();
        $this->postJson(route('admin.auth.login'), ['email' => User::factory()->customer()->create()->email, 'password' => 'password'])->assertUnprocessable();
    });
});

it('refuses a token older than 30 days', function () {
    $token = User::factory()->customer()->create()->createToken('store', ['store'])->plainTextToken;

    $this->withToken($token)->getJson(route('store.me.show'))->assertOk();

    $this->travel(30)->days();
    $this->travel(1)->minutes();
    app('auth')->forgetGuards();

    $this->withToken($token)->getJson(route('store.me.show'))->assertUnauthorized();
});

describe('cors', function () {
    it('allows the store and the admin panel', function (string $origin) {
        $this->withHeaders(['Origin' => $origin, 'Access-Control-Request-Method' => 'POST'])
            ->options('/api/v1/auth/login')
            ->assertHeader('Access-Control-Allow-Origin', $origin);
    })->with([fn () => Origin::fromUrl(config('smartlife.store_url')), fn () => Origin::fromUrl(config('smartlife.admin_url'))]);

    it('gives another site no CORS permission', function () {
        $response = $this->withHeaders(['Origin' => 'https://evil.example', 'Access-Control-Request-Method' => 'POST'])
            ->options('/api/v1/auth/login');

        // With one allowed origin (the store and the panel share a site) the header always names it,
        // and the browser refuses the mismatch; what matters is that it never names this site.
        expect($response->headers->get('Access-Control-Allow-Origin'))->not->toBe('https://evil.example');
    });
});
