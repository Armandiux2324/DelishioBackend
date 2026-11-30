<?php

namespace App\Services;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class GoogleIdentity
{
    public function verify(#[\SensitiveParameter] string $credential, #[\SensitiveParameter] string $nonce): array
    {
        $clientId = config('services.google.client_id');
        abort_unless(is_string($clientId) && $clientId !== '', 503, __('Google no está disponible.'));
        $keys = $this->keys();
        try {
            // The untrusted kid only selects a Google public key; it never authorizes a user.
            $header = json_decode(JWT::urlsafeB64Decode(explode('.', $credential)[0]), true, 8, JSON_THROW_ON_ERROR);
            if (! isset($keys[$header['kid'] ?? ''])) {
                $keys = $this->keys(true);
            }
            $claims = (array) JWT::decode($credential, $keys);
            $valid = in_array($claims['iss'] ?? null, ['accounts.google.com', 'https://accounts.google.com'], true)
                && ($claims['aud'] ?? null) === $clientId
                && (! isset($claims['azp']) || $claims['azp'] === $clientId)
                && is_int($claims['exp'] ?? null) && is_int($claims['iat'] ?? null)
                && is_string($claims['sub'] ?? null) && strlen($claims['sub']) > 0 && strlen($claims['sub']) <= 255
                && ($claims['email_verified'] ?? false) === true
                && is_string($claims['nonce'] ?? null) && hash_equals($nonce, $claims['nonce'])
                && Validator::make($claims, ['email' => ['required', 'string', 'email', 'max:255']])->passes();
            if (! $valid) {
                throw new \UnexpectedValueException('Invalid Google claims');
            }
        } catch (HttpException $exception) {
            throw $exception;
        } catch (Throwable) {
            abort(401, __('No se pudo verificar la cuenta de Google.'));
        }

        return ['sub' => $claims['sub'], 'email' => strtolower($claims['email']),
            'name' => is_string($claims['name'] ?? null) ? mb_substr($claims['name'], 0, 255) : '',
            'authoritative' => str_ends_with(strtolower($claims['email']), '@gmail.com') || ! empty($claims['hd'])];
    }

    private function keys(bool $refresh = false): array
    {
        $jwks = $refresh ? null : Cache::get('google-sign-in:jwks');
        if (! is_array($jwks)) {
            try {
                $response = Http::connectTimeout(3)->timeout(5)->get('https://www.googleapis.com/oauth2/v3/certs');
            } catch (ConnectionException) {
                abort(503, __('Google no está disponible.'));
            }
            abort_unless($response->successful() && is_array($response->json('keys')), 503, __('Google no está disponible.'));
            $jwks = ['keys' => array_values(array_filter($response->json('keys'), fn ($key) => ($key['kty'] ?? '') === 'RSA' && ($key['alg'] ?? 'RS256') === 'RS256'))];
            preg_match('/max-age=(\d+)/', $response->header('Cache-Control'), $matches);
            Cache::put('google-sign-in:jwks', $jwks, max(1, min((int) ($matches[1] ?? 3600), 86400)));
        }
        try {
            return JWK::parseKeySet($jwks, 'RS256');
        } catch (Throwable) {
            abort(503, __('Google no está disponible.'));
        }
    }
}
