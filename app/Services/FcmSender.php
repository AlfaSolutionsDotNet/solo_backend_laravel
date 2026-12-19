<?php

namespace App\Services;

use Google\Client;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class FcmSender
{
    // A false result means Firebase explicitly invalidated this registration.
    public function send(string $token, string $title, string $body, array $data): bool
    {
        $path = config('push.credentials');
        $credentials = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $project = $credentials['project_id'];
        $key = 'fcm.access.'.$project;
        $access = Cache::remember($key, 3000, function () use ($credentials) {
            $client = new Client();
            $client->setAuthConfig($credentials);
            $client->addScope('https://www.googleapis.com/auth/firebase.messaging');
            $client->setHttpClient(new \GuzzleHttp\Client(['timeout' => 10, 'connect_timeout' => 4]));
            return $client->fetchAccessTokenWithAssertion()['access_token']
                ?? throw new RuntimeException('FCM authentication failed');
        });
        $response = Http::withToken($access)->connectTimeout(4)->timeout(12)
            ->post("https://fcm.googleapis.com/v1/projects/{$project}/messages:send", [
                'message' => self::message($token, $title, $body, $data),
            ]);
        if ($response->status() === 401) {
            Cache::forget($key);
        }
        $details = (array) $response->json('error.details');
        $codes = array_column($details, 'errorCode');
        if (in_array('UNREGISTERED', $codes, true)) {
            return false;
        }
        if (!$response->successful() || !$response->json('name')) {
            // A generic INVALID_ARGUMENT can also mean a malformed message.
            if ($response->status() === 400 && in_array('INVALID_ARGUMENT', $codes, true)
                && $response->json('error.message') === 'The registration token is not a valid FCM registration token') {
                return false;
            }

            // Never log the raw response. It may echo private message data.
            $summary = ['HTTP '.$response->status()];
            foreach (array_merge([$response->json('error.status')], $codes) as $code) {
                if (is_string($code) && preg_match('/^[A-Z_]{2,48}$/D', $code)) {
                    $summary[] = $code;
                }
            }
            foreach ($details as $detail) {
                foreach ($detail['fieldViolations'] ?? [] as $violation) {
                    $field = $violation['field'] ?? '';
                    if (is_string($field) && preg_match('/^message[.](token|data|notification|apns|android)(?:[.][a-z_]+|\[\d+\])*$/D', $field)) {
                        $summary[] = 'field='.$field;
                    }
                }
            }
            throw new RuntimeException('FCM rejected delivery ('.implode(', ', array_unique($summary)).')');
        }
        return true;
    }

    public static function message(string $token, string $title, string $body, array $data): array
    {
        $event = $data['event_id'];
        return [
            'token' => $token,
            'notification' => ['title' => mb_substr($title, 0, 80), 'body' => mb_substr($body, 0, 240)],
            'data' => array_map('strval', $data),
            'android' => ['priority' => 'high', 'notification' => [
                'channel_id' => 'chatter', 'sound' => 'default', 'tag' => $event,
            ]],
            'apns' => [
                'headers' => ['apns-priority' => '10', 'apns-push-type' => 'alert', 'apns-collapse-id' => $event],
                'payload' => ['aps' => ['sound' => 'default', 'thread-id' => $data['conversation_id'] ?? $data['kind']]],
            ],
        ];
    }
}
