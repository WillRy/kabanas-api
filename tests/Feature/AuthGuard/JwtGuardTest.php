<?php

namespace Tests\Feature\AuthGuard;

use App\AuthGuard\JwtGuard;
use App\Models\User;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class JwtGuardTest extends \Tests\TestCase
{
    use RefreshDatabase;

    protected function guard(): JwtGuard
    {
        /** @var JwtGuard $guard */
        $guard = Auth::guard('api');

        return $guard;
    }

    protected function secret(): string
    {
        return config('auth.guards.api.secret') ?: config('app.key');
    }

    public function test_if_can_login(): void
    {
        $this->seed();

        $user = User::first();

        $tokens = $this->guard()->login($user);

        $this->assertIsObject($tokens);
        $this->assertObjectHasProperty('session', $tokens);
        $this->assertObjectHasProperty('token', $tokens);
        $this->assertObjectHasProperty('refresh_token', $tokens);

        $this->assertDatabaseHas('token_sessions', [
            'user_id' => $user->id,
            'id' => $tokens->session->id,
        ]);

        $this->assertDatabaseHas('refresh_token', [
            'token_session_id' => $tokens->session->id,
            'user_id' => $user->id,
            'token' => $tokens->refresh_token,
        ]);

        $refresh = DB::table('refresh_token')->where('token', $tokens->refresh_token)->first();

        $this->assertDatabaseHas('auth_token', [
            'token_session_id' => $tokens->session->id,
            'user_id' => $user->id,
            'token' => $tokens->token,
            'refresh_id' => $refresh->id,
        ]);

        $this->assertEquals($user->id, $this->guard()->user()->id);
    }

    public function test_if_can_login_with_cookies(): void
    {
        $this->seed();

        $user = User::factory(1)->create()->first();

        $response = $this->post('/api/auth/login?cookie=1', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response->assertStatus(201);
    }

    public function test_if_attempt_and_validate_check_credentials(): void
    {
        $this->seed();

        $this->assertFalse($this->guard()->validate(['email' => 'admin@admin.com', 'password' => 'wrongpassword']));
        $this->assertFalse($this->guard()->attempt(['email' => 'admin@admin.com', 'password' => 'wrongpassword']));

        $this->assertTrue($this->guard()->validate(['email' => 'admin@admin.com', 'password' => 'password']));

        $tokens = $this->guard()->attempt(['email' => 'admin@admin.com', 'password' => 'password']);

        $this->assertIsObject($tokens);
        $this->assertDatabaseHas('auth_token', [
            'token' => $tokens->token,
        ]);
    }

    public function test_if_access_token_expiration_follows_the_configured_ttl(): void
    {
        $this->seed();

        $tokens = $this->guard()->login(User::first());

        $payload = JWT::decode($tokens->token, new Key($this->secret(), 'HS256'));

        $this->assertEquals((int) config('auth.guards.api.ttl'), $payload->exp - $payload->iat);
        $this->assertEquals($tokens->session->id, $payload->session_id);

        $this->assertDatabaseHas('auth_token', [
            'token' => $tokens->token,
            'token_expiration' => Carbon::createFromTimestamp($payload->exp, config('app.timezone'))->format('Y-m-d H:i:s'),
        ]);
    }

    public function test_if_valid_token_authenticates_the_request(): void
    {
        $this->seed();

        $user = User::first();

        $tokens = $this->guard()->login($user);

        // a fresh guard, as in a new request
        Auth::forgetGuards();

        $response = $this->getJson('/api/user', ['Authorization' => 'Bearer '.$tokens->token]);

        $response->assertStatus(200);
        $response->assertJsonFragment(['id' => $user->id]);
    }

    public function test_if_token_of_revoked_session_is_rejected(): void
    {
        $this->seed();

        $tokens = $this->guard()->login(User::first());

        $this->guard()->deleteLoginByToken($tokens->token);

        Auth::forgetGuards();

        $response = $this->getJson('/api/user', ['Authorization' => 'Bearer '.$tokens->token]);

        $response->assertStatus(401);
    }

    public function test_if_signed_token_without_session_is_rejected(): void
    {
        $this->seed();

        $user = User::first();

        $token = JWT::encode([
            'sub' => $user->id,
            'iat' => time(),
            'exp' => time() + 60,
        ], $this->secret(), 'HS256');

        $response = $this->getJson('/api/user', ['Authorization' => 'Bearer '.$token]);

        $response->assertStatus(401);
    }

    public function test_if_invalid_token_is_rejected(): void
    {
        $response = $this->getJson('/api/user', ['Authorization' => 'Bearer invalid.token.here']);

        $response->assertStatus(401);
    }

    public function test_if_refresh_token_fails_with_inexistent_token(): void
    {
        $this->seed();

        $tokens = $this->guard()->login(User::first());

        DB::table('refresh_token')
            ->where('token', $tokens->refresh_token)
            ->delete();

        $this->expectException(\Exception::class);
        $this->guard()->refresh($tokens->refresh_token);
    }

    public function test_if_refresh_token_fails_with_expired_token(): void
    {
        $this->seed();

        $tokens = $this->guard()->login(User::first());

        // Manually expire the refresh token
        DB::table('refresh_token')
            ->where('token', $tokens->refresh_token)
            ->update(['token_expiration' => now()->subMinutes(1)]);

        $this->expectException(\Exception::class);
        $this->guard()->refresh($tokens->refresh_token);
    }

    public function test_if_refresh_token_works(): void
    {
        $this->seed();

        $user = User::first();

        $tokens = $this->guard()->login($user);

        $newTokens = $this->guard()->refresh($tokens->refresh_token);

        $this->assertIsObject($newTokens);
        $this->assertObjectHasProperty('token', $newTokens);
        $this->assertObjectHasProperty('refresh_token', $newTokens);

        $this->assertDatabaseHas('token_sessions', [
            'user_id' => $user->id,
            'id' => $tokens->session->id,
        ]);

        $this->assertDatabaseHas('refresh_token', [
            'token_session_id' => $tokens->session->id,
            'user_id' => $user->id,
            'token' => $newTokens->refresh_token,
        ]);

        $refresh = DB::table('refresh_token')->where('token', $newTokens->refresh_token)->first();

        $this->assertDatabaseHas('auth_token', [
            'token_session_id' => $tokens->session->id,
            'user_id' => $user->id,
            'token' => $newTokens->token,
            'refresh_id' => $refresh->id,
        ]);

        $this->assertDatabaseMissing('refresh_token', [
            'token' => $tokens->refresh_token,
            'used_at' => null,
        ]);
    }

    public function test_if_refresh_token_returns_same_refresh_with_sequencial_refresh(): void
    {
        $this->seed();

        $tokens = $this->guard()->login(User::first());

        $currentRefresh = $this->guard()->refresh($tokens->refresh_token);

        $finalRefresh = $this->guard()->refresh($tokens->refresh_token);
        $this->assertEquals($finalRefresh->refresh_token, $currentRefresh->refresh_token);

        $parent = DB::table('refresh_token')->where('token', $tokens->refresh_token)->first();

        $this->assertEquals(1, DB::table('refresh_token')->where('refresh_id', $parent->id)->count());
    }

    public function test_if_refresh_token_in_graceful_period_returns_newest_token_of_chain(): void
    {
        $this->seed();

        $tokens = $this->guard()->login(User::first());

        $firstRefresh = $this->guard()->refresh($tokens->refresh_token);
        $secondRefresh = $this->guard()->refresh($firstRefresh->refresh_token);

        $lateRefresh = $this->guard()->refresh($tokens->refresh_token);

        $this->assertEquals($secondRefresh->refresh_token, $lateRefresh->refresh_token);
    }

    public function test_if_refresh_token_reuse_after_graceful_period_revokes_session(): void
    {
        $this->seed();

        $tokens = $this->guard()->login(User::first());

        $newTokens = $this->guard()->refresh($tokens->refresh_token);

        $this->travel((int) config('auth.guards.api.refresh_grace') + 1)->seconds();

        try {
            $this->guard()->refresh($tokens->refresh_token);
            $this->fail('Reused refresh token should be rejected');
        } catch (\Exception $e) {
            $this->assertEquals('Invalid refresh token', $e->getMessage());
        }

        $this->assertDatabaseMissing('token_sessions', [
            'id' => $tokens->session->id,
        ]);

        $this->assertDatabaseMissing('refresh_token', [
            'token' => $newTokens->refresh_token,
        ]);

        $this->assertDatabaseMissing('auth_token', [
            'token' => $newTokens->token,
        ]);
    }

    public function test_if_refresh_uses_the_refresh_cookie(): void
    {
        $this->seed();

        $tokens = $this->guard()->login(User::first());

        $response = $this->withCredentials()
            ->withUnencryptedCookie('refresh_token', $tokens->refresh_token)
            ->postJson('/api/auth/refresh');

        $response->assertStatus(200);

        $refresh = DB::table('refresh_token')->where('token', $tokens->refresh_token)->first();

        $this->assertDatabaseHas('refresh_token', [
            'token' => $response->json('data.refresh_token'),
            'refresh_id' => $refresh->id,
        ]);
    }

    public function test_if_can_delete_login_by_token(): void
    {
        $this->seed();

        $tokens = $this->guard()->login(User::first());

        $this->guard()->deleteLoginByToken($tokens->token);

        $this->assertDatabaseMissing('token_sessions', [
            'id' => $tokens->session->id,
        ]);

        $this->assertDatabaseMissing('auth_token', [
            'token' => $tokens->token,
        ]);

        $this->assertDatabaseMissing('refresh_token', [
            'token' => $tokens->refresh_token,
        ]);
    }

    public function test_if_delete_login_by_token_exit_when_token_is_invalid(): void
    {
        $this->seed();

        $this->guard()->login(User::first());

        // Invalid token
        $return = $this->guard()->deleteLoginByToken('invalid.token.here');

        $this->assertFalse($return);
    }

    public function test_if_can_logout_by_tokens(): void
    {
        $this->seed();

        $user = User::first();

        $tokens = $this->guard()->login($user);

        $this->actingAs($user, 'api');

        $this->post('/api/logout', [], ['Authorization' => 'Bearer '.$tokens->token]);

        $this->assertDatabaseMissing('token_sessions', [
            'id' => $tokens->session->id,
        ]);

        $this->assertDatabaseMissing('auth_token', [
            'token' => $tokens->token,
        ]);

        $this->assertDatabaseMissing('refresh_token', [
            'token' => $tokens->refresh_token,
        ]);
    }

    public function test_if_can_delete_expired_tokens(): void
    {
        $this->seed();

        $tokens = $this->guard()->login(User::first());

        // Manually expire the auth token
        DB::table('auth_token')
            ->where('token', $tokens->token)
            ->update(['token_expiration' => now()->subMinutes(1)]);

        DB::table('refresh_token')
            ->where('token', $tokens->refresh_token)
            ->update(['token_expiration' => now()->subMinutes(1)]);

        $this->guard()->removeExpiredTokens();

        $this->assertDatabaseMissing('auth_token', [
            'token' => $tokens->token,
        ]);

        $this->assertDatabaseMissing('refresh_token', [
            'token' => $tokens->refresh_token,
        ]);
    }

    public function test_if_can_delete_tokens_by_session_id(): void
    {
        $this->seed();

        $tokens = $this->guard()->login(User::first());

        $this->guard()->deleteTokensBySession($tokens->session->id);

        $this->assertDatabaseMissing('auth_token', [
            'token' => $tokens->token,
        ]);

        $this->assertDatabaseMissing('refresh_token', [
            'token' => $tokens->refresh_token,
        ]);
    }

    public function test_if_can_clean_old_sessions()
    {
        $this->seed();

        $tokens = $this->guard()->login(User::first());

        DB::table('auth_token')
            ->where('token', $tokens->token)
            ->update(['token_expiration' => now()->subMinutes(1)]);

        DB::table('refresh_token')
            ->where('token', $tokens->refresh_token)
            ->update(['token_expiration' => now()->subMinutes(1)]);

        $this->guard()->cleanOldData();

        $this->assertDatabaseMissing('token_sessions', [
            'id' => $tokens->session->id,
        ]);

        $this->assertDatabaseMissing('auth_token', [
            'token' => $tokens->token,
        ]);

        $this->assertDatabaseMissing('refresh_token', [
            'token' => $tokens->refresh_token,
        ]);
    }
}
