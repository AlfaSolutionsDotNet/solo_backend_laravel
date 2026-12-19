<?php

namespace App\Http\Controllers;

use App\Services\PushNotifications;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class ChatPushController extends Controller
{
    public function __invoke(Request $request)
    {
        $secret = config('push.webhook_secret');
        $stamp = $request->header('X-Solo-Time', '');
        abort_unless($secret && ctype_digit($stamp) && abs(time() - (int) $stamp) <= 300 &&
            hash_equals(hash_hmac('sha256', $stamp.'.'.$request->getContent(), $secret),
                $request->header('X-Solo-Signature', '')), 403);

        // Use the original bytes, before Laravel trims leading and trailing spaces.
        $event = json_decode($request->getContent(), true);
        $session = PersonalAccessToken::find($event['session']);
        $actor = $session?->tokenable;
        $proof = implode('|', ['chat-v1', $event['conversation'], $event['id'],
            $event['sender'], $event['type'], $event['text']]);
        if (!$actor instanceof \App\Models\User || !$session->can('mobile') ||
            $session->created_at->lt(now()->subDays(90)) || $actor->is_block ||
            (int) $actor->id !== $event['sender'] ||
            !hash_equals(hash_hmac('sha256', $proof, $session->token), $event['proof'])) {
            // Invalid or revoked sender. Retrying this Firestore event won't fix it.
            return response()->noContent()->header('X-Solo-Chat', 'sender-rejected');
        }
        $body = trim($event['text']) ?: match ($event['type']) {
            'IMAGE' => 'Sent a photo', 'VIDEO' => 'Sent a video',
            'STORY_REPLY' => 'Replied to your story', default => 'New message',
        };
        PushNotifications::chat($event['conversation'], $event['id'], $actor->id, mb_substr($body, 0, 200));
        return response()->noContent();
    }
}
