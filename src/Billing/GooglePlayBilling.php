<?php

namespace GamePlatform\Billing;

use Firebase\JWT\JWT;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The little of the Google Play Developer API the games use: checking a one-off
 * purchase made in the Android app, and acknowledging it (Google refunds purchases
 * left unacknowledged for three days). Signs in as a service account, set in
 * services.google_play (package_name, credentials: a JSON key or a path to one).
 * Kept in one class so tests can stand in for it.
 */
class GooglePlayBilling
{
    private const string API = 'https://androidpublisher.googleapis.com/androidpublisher/v3/applications';

    public function configured(): bool
    {
        return Config::get('services.google_play.package_name') && Config::get('services.google_play.credentials');
    }

    /**
     * The purchase Google knows by this token, or null if there's none (or it isn't
     * for this product).
     *
     * @return array{orderId: string|null, purchased: bool, acknowledged: bool}|null
     */
    public function purchase(string $productId, string $token): ?array
    {
        $response = Http::withToken($this->accessToken())
            ->acceptJson()
            ->get($this->url($productId, $token));

        if (in_array($response->status(), [400, 404, 410], true)) {
            return null;
        }
        $response->throw();

        return [
            'orderId' => is_string($response->json('orderId')) ? $response->json('orderId') : null,
            // 0 purchased, 1 cancelled, 2 pending.
            'purchased' => (int) $response->json('purchaseState', -1) === 0,
            'acknowledged' => (int) $response->json('acknowledgementState', 0) === 1,
        ];
    }

    /** @throws RequestException */
    public function acknowledge(string $productId, string $token): void
    {
        Http::withToken($this->accessToken())
            ->acceptJson()
            ->post($this->url($productId, $token).':acknowledge')
            ->throw();
    }

    private function url(string $productId, string $token): string
    {
        return sprintf('%s/%s/purchases/products/%s/tokens/%s',
            self::API,
            rawurlencode(Config::string('services.google_play.package_name')),
            rawurlencode($productId),
            rawurlencode($token),
        );
    }

    private function accessToken(): string
    {
        return Cache::remember('game-platform.google-play.token', now()->addMinutes(50), function (): string {
            $key = $this->credentials();
            $now = time();
            $assertion = JWT::encode([
                'iss' => $key['client_email'],
                'scope' => 'https://www.googleapis.com/auth/androidpublisher',
                'aud' => 'https://oauth2.googleapis.com/token',
                'iat' => $now,
                'exp' => $now + 3600,
            ], $key['private_key'], 'RS256');

            $token = Http::asForm()->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $assertion,
            ])->throw()->json('access_token');

            if (! is_string($token)) {
                throw new RuntimeException('Google gave no access token.');
            }

            return $token;
        });
    }

    /** @return array{client_email: string, private_key: string} */
    private function credentials(): array
    {
        $credentials = Config::string('services.google_play.credentials');
        $json = str_starts_with(ltrim($credentials), '{') ? $credentials : (string) @file_get_contents($credentials);
        $key = json_decode($json, true);

        if (! is_array($key) || ! is_string($key['client_email'] ?? null) || ! is_string($key['private_key'] ?? null)) {
            throw new RuntimeException('services.google_play.credentials must be a service-account JSON key, or the path to one.');
        }

        return ['client_email' => $key['client_email'], 'private_key' => $key['private_key']];
    }
}
