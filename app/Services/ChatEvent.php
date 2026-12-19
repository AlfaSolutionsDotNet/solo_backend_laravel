<?php

namespace App\Services;

use Laravel\Sanctum\PersonalAccessToken;

class ChatEvent
{
    public static function accept(string $body, string $stamp, string $signature, int $window = 300): bool
    {
        $secret = config('push.webhook_secret');
        if (!$secret || !ctype_digit($stamp) || (int) $stamp > time() + 300 ||
            (int) $stamp < time() - $window ||
            !hash_equals(hash_hmac('sha256', $stamp.'.'.$body, $secret), $signature)) {
            throw new \UnexpectedValueException('Invalid chat signature or timestamp');
        }

        $event = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $session = PersonalAccessToken::find($event['session']);
        $actor = $session?->tokenable;
        $proof = implode('|', ['chat-v1', $event['conversation'], $event['id'],
            $event['sender'], $event['type'], $event['text']]);
        if (!$actor instanceof \App\Models\User || !$session->can('mobile') ||
            $session->created_at->lt(now()->subDays(90)) || $actor->is_block ||
            (int) $actor->id !== $event['sender'] ||
            !hash_equals(hash_hmac('sha256', $proof, $session->token), $event['proof'])) {
            // Invalid or revoked sender. Retrying this Firestore event won't fix it.
            return false;
        }
        $body = trim($event['text']) ?: match ($event['type']) {
            'IMAGE' => 'Sent a photo', 'VIDEO' => 'Sent a video',
            'STORY_REPLY' => 'Replied to your story', default => 'New message',
        };
        PushNotifications::chat($event['conversation'], $event['id'], $actor->id, mb_substr($body, 0, 200));
        return true;
    }
}
