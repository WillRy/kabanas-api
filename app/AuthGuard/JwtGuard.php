<?php

namespace App\AuthGuard;

use Exception;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * JWT guard with server side sessions: every access token belongs to a session
 * stored in the database, so it can be revoked, and is renewed by rotating refresh tokens.
 *
 * Requirements to reuse it in another project:
 * - the token_sessions, refresh_token and auth_token tables (create_token_tables migration)
 * - registering the driver with Auth::extend('jwt', ...) passing the guard config
 * - the token and refresh_token cookies excluded from cookie encryption, when cookies are used
 *
 * Guard config options (seconds): secret (defaults to app.key), ttl, refresh_ttl, refresh_grace
 */
class JwtGuard implements Guard
{
    use \Illuminate\Auth\GuardHelpers;

    protected $request;

    protected string $secret;

    // validade do access token
    protected $ttl = 60;

    // validade do refresh token
    protected int $refreshTtl = 25200;

    // usado para gerar graceful period do refresh token
    protected int $refreshGrace = 30;

    protected $claims = [];

    protected bool $useCookies = false;

    protected string $sessionsTable = 'token_sessions';

    protected string $refreshTokensTable = 'refresh_token';

    protected string $accessTokensTable = 'auth_token';

    protected string $accessTokenCookie = 'token';

    protected string $refreshTokenCookie = 'refresh_token';

    protected string $cookieSameSite = 'Lax';

    public function __construct(UserProvider $provider, Request $request, array $config = [])
    {
        $this->provider = $provider;
        $this->request = $request;

        $this->secret = ($config['secret'] ?? null) ?: config('app.key');
        $this->ttl = (int) ($config['ttl'] ?? $this->ttl);
        $this->refreshTtl = (int) ($config['refresh_ttl'] ?? $this->refreshTtl);
        $this->refreshGrace = (int) ($config['refresh_grace'] ?? $this->refreshGrace);
    }

    public function setRequest(Request $request)
    {
        $this->request = $request;

        return $this;
    }

    public function setTTL($ttl)
    {
        $this->ttl = $ttl;

        return $this;
    }

    public function claims(array $claims)
    {
        $this->claims = $claims;

        return $this;
    }

    /**
     * Also write the generated tokens to cookies
     */
    public function useCookies(bool $useCookies = true)
    {
        $this->useCookies = $useCookies;

        return $this;
    }

    /**
     * Validate the credentials and log the user in
     *
     * @return stdClass|false
     */
    public function attempt(array $credentials = [])
    {
        $user = $this->provider->retrieveByCredentials($credentials);

        if ($user && $this->provider->validateCredentials($user, $credentials)) {
            return $this->login($user);
        }

        return false;
    }

    /**
     * Register user authentication
     * persisting tokens in the database and
     * returning the generated tokens
     */
    public function login(Authenticatable $user): stdClass
    {
        $createdTokens = DB::transaction(function () use ($user) {
            $tokenSessionId = DB::table($this->sessionsTable)->insertGetId([
                'user_id' => $user->getAuthIdentifier(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $createdTokens = new stdClass;
            $createdTokens->session = DB::table($this->sessionsTable)->where('id', $tokenSessionId)->first();
            [$createdTokens->token, $tokenExpiration] = $this->createAccessToken($user, $tokenSessionId);
            $createdTokens->refresh_token = $this->createRefreshToken();

            $refreshId = DB::table($this->refreshTokensTable)
                ->insertGetId([
                    'token_session_id' => $tokenSessionId,
                    'user_id' => $user->getAuthIdentifier(),
                    'token' => $createdTokens->refresh_token,
                    'token_expiration' => now()->addSeconds($this->refreshTtl),
                ]);

            DB::table($this->accessTokensTable)
                ->insert([
                    'token_session_id' => $tokenSessionId,
                    'user_id' => $user->getAuthIdentifier(),
                    'token' => $createdTokens->token,
                    'token_expiration' => $tokenExpiration,
                    'refresh_id' => $refreshId,
                ]);

            return $createdTokens;
        });

        $this->setCookie($this->accessTokenCookie, $createdTokens->token);
        $this->setCookie($this->refreshTokenCookie, $createdTokens->refresh_token);

        $this->setUser($user);

        return $createdTokens;
    }

    /**
     * Perform the refresh token process, including:
     * - Check token expiration
     * - Generate new access token
     * - Generate or reuse refresh token
     * - Invalidate old refresh token (mark used)
     * - Revoke the whole session when a used refresh token is reused
     *   after the graceful period (possible token theft)
     *
     * Without a refresh token, the refresh cookie is used and the new tokens are written to cookies
     */
    public function refresh(?string $refreshToken = null): stdClass
    {
        if (empty($refreshToken) && $this->request->hasCookie($this->refreshTokenCookie)) {
            $refreshToken = $this->request->cookie($this->refreshTokenCookie);
            $this->useCookies = true;
        }

        if (empty($refreshToken)) {
            throw new AuthenticationException('Invalid refresh token');
        }

        $this->removeExpiredTokens();

        $generatedTokens = DB::transaction(function () use ($refreshToken) {
            // lock the row so concurrent refreshes with the same token run one at a time
            // and the later ones reuse the child token created by the first
            $tokenInfo = DB::table($this->refreshTokensTable)
                ->where('token', '=', $refreshToken)
                ->whereRaw('(token_expiration > ?)', [now()])
                ->lockForUpdate()
                ->first();

            if (empty($tokenInfo)) {
                throw new AuthenticationException('Invalid refresh token');
            }

            if (! empty($tokenInfo->used_at)) {
                $gracefulLimit = Carbon::parse($tokenInfo->used_at)->addSeconds($this->refreshGrace);

                if (now()->greaterThan($gracefulLimit)) {
                    DB::table($this->sessionsTable)
                        ->where('id', '=', $tokenInfo->token_session_id)
                        ->delete();

                    // returning instead of throwing so the session removal is committed
                    return null;
                }
            }

            $user = $this->provider->retrieveById($tokenInfo->user_id);

            if (empty($user)) {
                throw new AuthenticationException('Invalid refresh token');
            }

            $tokenSessionId = $tokenInfo->token_session_id;

            $generatedTokens = new stdClass;

            $currentValidToken = $this->getValidRefreshToken($tokenInfo->id);

            // the child may have been rotated as well, follow the chain to the newest token
            while (! empty($currentValidToken->used_at) && $nextToken = $this->getValidRefreshToken($currentValidToken->id)) {
                $currentValidToken = $nextToken;
            }

            if (empty($currentValidToken)) {

                if (! empty($tokenInfo->used_at)) {
                    throw new AuthenticationException('Invalid refresh token');
                }

                $generatedTokens->refresh_token = $this->createRefreshToken();

                $refreshTokenId = DB::table($this->refreshTokensTable)
                    ->insertGetId([
                        'token_session_id' => $tokenSessionId,
                        'user_id' => $tokenInfo->user_id,
                        'token' => $generatedTokens->refresh_token,
                        'token_expiration' => now()->addSeconds($this->refreshTtl),
                        'refresh_id' => $tokenInfo->id,
                    ]);
            } else {
                $generatedTokens->refresh_token = $currentValidToken->token;
                $refreshTokenId = $currentValidToken->id;
            }

            [$generatedTokens->token, $tokenExpiration] = $this->createAccessToken($user, $tokenSessionId);

            DB::table($this->accessTokensTable)
                ->insert([
                    'token_session_id' => $tokenSessionId,
                    'user_id' => $tokenInfo->user_id,
                    'token' => $generatedTokens->token,
                    'token_expiration' => $tokenExpiration,
                    'refresh_id' => $refreshTokenId,
                ]);

            if (empty($tokenInfo->used_at)) {
                // keep the original expiration so a reuse after the graceful period can be detected
                DB::table($this->refreshTokensTable)
                    ->where([
                        'id' => $tokenInfo->id,
                    ])
                    ->update([
                        'used_at' => now(),
                    ]);
            }

            $this->setUser($user);

            return $generatedTokens;
        }, 3);

        if (empty($generatedTokens)) {
            throw new AuthenticationException('Invalid refresh token');
        }

        $this->setCookie($this->accessTokenCookie, $generatedTokens->token);
        $this->setCookie($this->refreshTokenCookie, $generatedTokens->refresh_token);

        return $generatedTokens;
    }

    /**
     * Revoke the session of the request token and clear the cookies
     */
    public function logout()
    {
        $token = $this->getTokenForRequest();

        if (! empty($token)) {
            $this->deleteLoginByToken($token);
        }

        // cookies received in the request are expired as well
        if ($this->request->hasCookie($this->accessTokenCookie) || $this->request->hasCookie($this->refreshTokenCookie)) {
            $this->useCookies = true;
        }

        $this->setCookie($this->accessTokenCookie, '', true);
        $this->setCookie($this->refreshTokenCookie, '', true);

        $this->user = null;

        return true;
    }

    /**
     * Get the currently authenticated user.
     *
     * @return \Illuminate\Contracts\Auth\Authenticatable|null
     */
    public function user()
    {
        if (! is_null($this->user)) {
            return $this->user;
        }

        $token = $this->getTokenForRequest();

        if (empty($token)) {
            return null;
        }

        try {
            $credentials = JWT::decode($token, new Key($this->secret, 'HS256'));
        } catch (Exception $e) {
            // Token inválido (expirado, assinatura incorreta, etc.)
            return null;
        }

        // 'sub' (subject) é o padrão para o ID do usuário no payload do JWT.
        // O token só é aceito enquanto sua sessão estiver ativa, permitindo a revogação.
        if (empty($credentials->sub) || empty($credentials->session_id) || ! $this->isTokenActive($token, $credentials->session_id)) {
            return null;
        }

        return $this->user = $this->provider->retrieveById($credentials->sub);
    }

    /**
     * Validate a user's credentials.
     *
     * @return bool
     */
    public function validate(array $credentials = [])
    {
        $user = $this->provider->retrieveByCredentials($credentials);

        return ! is_null($user) && $this->provider->validateCredentials($user, $credentials);
    }

    /**
     * Get the access token from the Authorization header or from the cookie
     */
    public function getTokenForRequest(): ?string
    {
        $token = $this->request->bearerToken() ?: $this->request->cookie($this->accessTokenCookie);

        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * Log out the user based on a token
     */
    public function deleteLoginByToken(string $token): bool
    {
        $token = DB::table($this->accessTokensTable)
            ->where('token', '=', $token)
            ->first();

        if (empty($token)) {
            return false;
        }

        DB::table($this->sessionsTable)
            ->where('id', '=', $token->token_session_id)
            ->delete();

        return true;
    }

    public function deleteTokensBySession(int $tokenSessionId): void
    {
        DB::table($this->refreshTokensTable)
            ->where('token_session_id', '=', $tokenSessionId)
            ->delete();

        DB::table($this->accessTokensTable)
            ->where('token_session_id', '=', $tokenSessionId)
            ->delete();
    }

    public function removeExpiredTokens(): void
    {
        DB::table($this->refreshTokensTable)
            ->whereRaw('(token_expiration < ?)', [now()])
            ->delete();

        DB::table($this->accessTokensTable)
            ->whereRaw('(token_expiration < ?)', [now()])
            ->delete();
    }

    /**
     * Remove sessions without any valid token
     */
    public function cleanOldData(): void
    {
        DB::table($this->sessionsTable)
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from($this->accessTokensTable)
                    ->whereColumn("{$this->accessTokensTable}.token_session_id", "{$this->sessionsTable}.id")
                    ->where("{$this->accessTokensTable}.token_expiration", '>=', now());
            })
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from($this->refreshTokensTable)
                    ->whereColumn("{$this->refreshTokensTable}.token_session_id", "{$this->sessionsTable}.id")
                    ->where("{$this->refreshTokensTable}.token_expiration", '>=', now());
            })
            ->delete();
    }

    /**
     * Generate the signed access token, returning the token and its expiration
     *
     * @return array{0: string, 1: \Illuminate\Support\Carbon}
     */
    protected function createAccessToken(Authenticatable $user, int $sessionId): array
    {
        $issuedAt = now();
        $expiration = $issuedAt->copy()->addSeconds($this->ttl);

        $payload = array_merge($this->claims, [
            'iss' => url('/'), // Emissor do token
            'sub' => $user->getAuthIdentifier(), // Assunto do token (ID do usuário)
            'session_id' => $sessionId, // Sessão do token, usada para revogá-lo
            'iat' => $issuedAt->getTimestamp(), // Hora em que o token foi emitido
            'exp' => $expiration->getTimestamp(), // Hora de expiração do token
        ]);

        return [JWT::encode($payload, $this->secret, 'HS256'), $expiration];
    }

    /**
     * Generate opaque refresh token
     */
    protected function createRefreshToken(): string
    {
        return Str::random(64);
    }

    /**
     * Check if the access token is still registered in its session
     */
    protected function isTokenActive(string $token, int $sessionId): bool
    {
        return DB::table($this->accessTokensTable)
            ->where('token_session_id', '=', $sessionId)
            ->where('token', '=', $token)
            ->whereRaw('(token_expiration > ?)', [now()])
            ->exists();
    }

    protected function getValidRefreshToken(int $parentRefreshId): ?object
    {
        return DB::table($this->refreshTokensTable)
            ->where('refresh_id', '=', $parentRefreshId)
            ->whereRaw('(token_expiration > ?)', [now()])
            ->orderBy('id', 'desc')
            ->lockForUpdate()
            ->first();
    }

    protected function setCookie(string $name, string $value, bool $forceExpire = false, bool $httpOnly = true)
    {
        if (! $this->useCookies) {
            return;
        }

        setcookie($name, $value, [
            'expires' => $forceExpire ? time() - 3600 : time() + $this->refreshTtl,
            'path' => '/',
            'secure' => true,
            'httponly' => $httpOnly,
            'samesite' => $this->cookieSameSite,
        ]);
    }
}
