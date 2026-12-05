<?php

namespace App\Services;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class LoginIdentity
{
    public function verify(int $type, string $token): ?array
    {
        if ($token === '') {
            return null;
        }

        try {
            if ($type === 0) {
                $claims = (array) $this->decode($token, 'https://www.googleapis.com/oauth2/v3/certs', true);
                if (!in_array($claims['aud'] ?? null, config('services.google_sign_in.client_ids'), true)
                    || !in_array($claims['iss'] ?? null, ['accounts.google.com', 'https://accounts.google.com'], true)
                    || ($claims['email_verified'] ?? false) !== true
                    || empty($claims['email'])) {
                    return null;
                }

                return ['identity' => strtolower($claims['email']), 'verified' => true];
            }

            if ($type === 1) {
                $claims = $this->decode($token, 'https://appleid.apple.com/auth/keys', true);
                if ($claims->iss !== 'https://appleid.apple.com'
                    || $claims->aud !== config('services.apple_sign_in.client_id')) {
                    return null;
                }

                $email = $claims->email ?? null;
                $emailVerified = in_array($claims->email_verified ?? null, [true, 'true'], true);
                return [
                    'identity' => $claims->sub,
                    'verified' => true,
                    'email' => $emailVerified && is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL)
                        ? strtolower($email) : null,
                ];
            }

            if ($type !== 2) {
                return null;
            }

            $project = config('services.firebase_auth.project_id');
            $claims = $this->decode(
                $token,
                'https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com',
                false
            );
            if ($claims->iss !== 'https://securetoken.google.com/'.$project
                || $claims->aud !== $project
                || !is_int($claims->auth_time ?? null) || $claims->auth_time > time()
                || ($claims->firebase->sign_in_provider ?? null) !== 'password'
                || empty($claims->email)) {
                return null;
            }

            return [
                'identity' => strtolower($claims->email),
                'subject' => $claims->sub,
                'verified' => ($claims->email_verified ?? false) === true,
            ];
        } catch (Throwable $exception) {
            return null;
        }
    }

    private function decode(string $token, string $url, bool $jwks): object
    {
        $cacheKey = 'login-signing-keys:'.$url;
        $keys = Cache::get($cacheKey);
        if ($keys === null) {
            $response = Http::timeout(5)->get($url)->throw();
            $keys = $response->json();
            preg_match('/\bmax-age=(\d+)/i', $response->header('Cache-Control') ?? '', $maxAge);
            Cache::put($cacheKey, $keys, min(3600, (int) ($maxAge[1] ?? 300)));
        }
        $keys = $jwks ? JWK::parseKeySet($keys, 'RS256') : array_map(
            static fn ($certificate) => new Key($certificate, 'RS256'),
            $keys
        );
        $claims = JWT::decode($token, $keys);
        if (!is_int($claims->exp ?? null) || !is_int($claims->iat ?? null)
            || $claims->iat > time()
            || !is_string($claims->sub ?? null) || $claims->sub === ''
            || strlen($claims->sub) > 128) {
            throw new \UnexpectedValueException('Invalid identity claims.');
        }

        return $claims;
    }
}
