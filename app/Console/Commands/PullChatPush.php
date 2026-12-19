<?php

namespace App\Console\Commands;

use App\Services\ChatEvent;
use Google\Client;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class PullChatPush extends Command
{
    protected $signature = 'chat:pull';
    protected $description = 'Import signed chat notifications from Google Pub/Sub';
    private const URL = 'https://pubsub.googleapis.com/v1/projects/solo-e8462/subscriptions/solo-chat-laravel:';
    private const KEY = 'pubsub.access.solo-e8462';

    public function handle(): int
    {
        $token = Cache::remember(self::KEY, 3000, function () {
            $client = new Client();
            $client->setAuthConfig(config('push.credentials'));
            $client->addScope('https://www.googleapis.com/auth/pubsub');
            $client->setHttpClient(new \GuzzleHttp\Client(['timeout' => 10, 'connect_timeout' => 4]));
            return $client->fetchAccessTokenWithAssertion()['access_token']
                ?? throw new RuntimeException('Pub/Sub authentication failed');
        });

        $batch = $this->post($token, 'pull', ['maxMessages' => 100, 'returnImmediately' => true]);
        $ids = [];
        $failed = $rejected = 0;
        foreach ($batch['receivedMessages'] ?? [] as $item) {
            try {
                $message = $item['message'];
                $attributes = $message['attributes'] ?? [];
                $accepted = ChatEvent::accept(base64_decode($message['data'], true),
                    $attributes['stamp'] ?? '', $attributes['signature'] ?? '', 86400);
                if (!$accepted) {
                    $rejected++;
                }
                // The database transaction has committed or the sender is permanently invalid.
                $ids[] = $item['ackId'];
            } catch (\Throwable $error) {
                $failed++;
                logger()->error('Chat import failed', ['exception_type' => get_class($error)]);
            }
        }
        if ($ids) {
            $this->post($token, 'acknowledge', ['ackIds' => $ids]);
        }
        $this->info(sprintf('Acknowledged %d, sender rejected %d, pending retry %d', count($ids), $rejected, $failed));
        if ($rejected) {
            logger()->warning('Chat sender rejected', ['count' => $rejected]);
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function post(string $token, string $method, array $payload): array
    {
        $response = Http::withToken($token)->connectTimeout(4)->timeout(12)
            ->post(self::URL.$method, $payload);
        if ($response->status() === 401) {
            Cache::forget(self::KEY);
        }
        if (!$response->successful() || !is_array($response->json())) {
            throw new RuntimeException("Pub/Sub {$method} failed (HTTP ".$response->status().')');
        }
        return $response->json();
    }
}
