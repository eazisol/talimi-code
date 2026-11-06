<?php

namespace App\Services;

use GuzzleHttp\RequestOptions;
use Laravel\Socialite\Two\GoogleProvider;

/**
 * Socialite's Google driver with endpoints that can be redirected through
 * config (a local stub standing in for Google). Any endpoint left at Google's
 * default keeps Socialite's own behaviour, so production is unchanged.
 */
class ConfigurableGoogleProvider extends GoogleProvider
{
    protected function getAuthUrl($state)
    {
        $url = (string) config('services.google.oauth_auth_url', GoogleService::DEFAULT_AUTH_URL);

        return $url === GoogleService::DEFAULT_AUTH_URL
            ? parent::getAuthUrl($state)
            : $this->buildAuthUrlFromBase($url, $state);
    }

    protected function getTokenUrl()
    {
        $url = (string) config('services.google.oauth_token_url', GoogleService::DEFAULT_TOKEN_URL);

        return $url === GoogleService::DEFAULT_TOKEN_URL ? parent::getTokenUrl() : $url;
    }

    protected function getUserByToken($token)
    {
        if (GoogleService::apiBase() === GoogleService::DEFAULT_API_BASE || $this->isJwtToken($token)) {
            return parent::getUserByToken($token);
        }

        $response = $this->getHttpClient()->get(GoogleService::apiBase().'/oauth2/v3/userinfo', [
            RequestOptions::QUERY => ['prettyPrint' => 'false'],
            RequestOptions::HEADERS => ['Authorization' => 'Bearer '.$token],
        ]);

        return json_decode((string) $response->getBody(), true);
    }
}
