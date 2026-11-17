<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Github\Concerns;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\User;

trait AuthorizesGithubAccounts
{
    protected const int ACCOUNT_KEY_TTL = 600;

    public function accountKey(User $user): ?string
    {
        $login = $user->username() ?? $user->id();

        if ($login === '') {
            return null;
        }

        $key = $this->cache()->get($this->accountKeyCacheKey($login));

        if (is_string($key)) {
            return $key;
        }

        $found = $this->find('users/'.rawurlencode($login));

        return isset($found['id']) ? $this->rememberAccountKey($login, (string) $found['id']) : null;
    }

    public function authorizationUrl(string $redirectUrl, string $state): string
    {
        return $this->webUrl('login/oauth/authorize').'?'.http_build_query([
            'client_id' => $this->oauthCredential('client_id'),
            'redirect_uri' => $redirectUrl,
            'state' => $state,
        ]);
    }

    public function authorizedUser(string $code, string $redirectUrl): User
    {
        try {
            $token = Http::acceptJson()
                ->timeout(static::API_TIMEOUT)
                ->post($this->webUrl('login/oauth/access_token'), [
                    'client_id' => $this->oauthCredential('client_id'),
                    'client_secret' => $this->oauthCredential('client_secret'),
                    'code' => $code,
                    'redirect_uri' => $redirectUrl,
                ])
                ->throw()
                ->json('access_token');
        } catch (RequestException $requestException) {
            throw new DriverException('GitHub rejected the OAuth code exchange.', $requestException->getCode(), $requestException);
        }

        if (! is_string($token) || $token === '') {
            throw new DriverException('GitHub did not return an OAuth access token.');
        }

        $data = (array) $this->request('GET', 'user', [], $token)->json();

        if (! isset($data['id'], $data['login'])) {
            throw new DriverException('GitHub did not return the authorized user.');
        }

        return $this->user($data);
    }

    protected function rememberAccountKey(string $login, string $id): string
    {
        $this->cache()->put($this->accountKeyCacheKey($login), $id, static::ACCOUNT_KEY_TTL);

        return $id;
    }

    protected function accountKeyCacheKey(string $login): string
    {
        return $this->cacheKey('github-account', null, $this->connection(), mb_strtolower($login));
    }

    protected function oauthCredential(string $key): string
    {
        $value = $this->token($key);

        if ($value === '') {
            throw new DriverException("The GitHub connection [{$this->connection()}] has no [{$key}] configured for account linking.");
        }

        return $value;
    }
}
