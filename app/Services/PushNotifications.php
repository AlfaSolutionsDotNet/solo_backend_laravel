<?php

namespace App\Services;

use App\Jobs\SendPush;
use App\Models\Constants;
use App\Models\SavedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;

class PushNotifications
{
    public static function register(int $user, int $session, ?string $token): void
    {
        $token = trim((string) $token);
        if ($token === '' || $token === 'unavailable') {
            return;
        }
        DB::transaction(function () use ($session, $token, $user) {
            $hash = hash('sha256', $token);
            // A physical installation belongs only to its currently active account.
            DB::table('push_devices')->where('session_id', $session)->orWhere('token_hash', $hash)->delete();
            DB::table('push_devices')->insert([
                'session_id' => $session, 'user_id' => $user, 'token_hash' => $hash, 'token' => $token,
            ]);
        }, 3);
    }

    public static function devices()
    {
        return DB::table('push_devices as d')
            ->join('users as u', 'u.id', '=', 'd.user_id')
            ->join('personal_access_tokens as s', 's.id', '=', 'd.session_id')
            ->whereColumn('s.tokenable_id', 'd.user_id')
            ->where('s.created_at', '>=', now()->subDays(90))
            ->where('u.is_push_notifications', 1)->where('u.is_block', 0);
    }

    public static function enqueue($devices, array $data, int $delay = 0): void
    {
        $data['event_id'] ??= (string) Str::uuid();
        foreach ($devices->select('d.session_id')->lazyById(500, 'd.session_id', 'session_id') as $device) {
            $job = new SendPush($device->session_id, $data);
            if ($delay) {
                $job->delay(now()->addSeconds($delay));
            }
            Bus::dispatch($job);
        }
    }

    public static function activity(SavedNotification $activity): void
    {
        $owner = (int) $activity->my_user_id;
        $actor = (int) $activity->user_id;
        if (!$owner || !$actor || $owner === $actor) {
            return;
        }
        $type = (int) $activity->type;
        $post = (int) $activity->post_id;
        $devices = self::devices()->where('d.user_id', $owner);
        if (in_array($type, [Constants::notificationTypePostLike, Constants::notificationTypeComment], true)) {
            if (!$post || !$devices->exists()) {
                return;
            }
            DB::transaction(function () use ($devices, $activity, $owner, $type, $post) {
                $key = "post:$owner:$type:$post";
                $created = DB::table('push_events')->insertOrIgnore(['event_key' => $key, 'created_at' => now()]);
                $batch = DB::table('push_events')->where('event_key', $key)->lockForUpdate()->first();
                DB::table('push_activity')->insert([
                    'notification_id' => $activity->id, 'event_id' => $batch->id,
                ]);
                if ($created) {
                    self::enqueue($devices, [
                        'kind' => 'post', 'target_id' => $post, 'type' => $type, 'batch' => $batch->id,
                    ], config('push.group_seconds'));
                }
            }, 3);
            return;
        }
        [$kind, $id] = match ($type) {
            Constants::notificationTypeFollow => ['profile', $actor],
            Constants::notificationTypeReelLike, Constants::notificationTypeAddReelComment => ['reel', $activity->reel_id],
            Constants::notificationTypeInviteRoom => ['invitation', $activity->room_id],
            default => ['room', $activity->room_id],
        };
        if ($id) {
            self::enqueue($devices, [
                'kind' => $kind, 'target_id' => $id, 'type' => $type,
                'actor' => $actor, 'activity' => $activity->id,
            ]);
        }
    }

    public static function members(int $room)
    {
        return DB::table('room_users')->where('room_id', $room)->whereIn('type', [2, 3, 5]);
    }

    public static function chat(string $conversation, string $message, int $sender, string $preview): void
    {
        if (preg_match('/^room_([1-9][0-9]*)$/D', $conversation, $match)) {
            $target = (int) $match[1];
            if (!self::members($target)->where('user_id', $sender)->exists()) {
                return;
            }
            $devices = self::devices()->whereIn('d.user_id', self::members($target)
                ->where(fn ($q) => $q->where('is_mute', 0)->orWhereNull('is_mute'))->select('user_id'));
            $kind = 'room_chat';
        } elseif (preg_match('/^([1-9][0-9]*)-([1-9][0-9]*)$/D', $conversation, $match)) {
            $pair = [(int) $match[1], (int) $match[2]];
            if ($pair[0] >= $pair[1] || !in_array($sender, $pair, true)) {
                return;
            }
            $recipient = $pair[0] === $sender ? $pair[1] : $pair[0];
            $devices = self::devices()->where('d.user_id', $recipient);
            $kind = 'chat';
            $target = $sender;
        } else {
            return;
        }

        DB::transaction(function () use ($devices, $kind, $target, $sender, $conversation, $message, $preview) {
            $event = hash('sha256', "$conversation/$message");
            if (!DB::table('push_events')->insertOrIgnore(['event_key' => $event, 'created_at' => now()])) {
                return;
            }
            self::enqueue($devices->where('d.user_id', '!=', $sender), [
                'event_id' => $event, 'kind' => $kind, 'target_id' => $target,
                'conversation_id' => $conversation, 'actor' => $sender, 'body' => $preview,
            ]);
        }, 3);
    }
}
