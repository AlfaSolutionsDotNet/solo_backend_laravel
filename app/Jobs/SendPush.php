<?php

namespace App\Jobs;

use App\Models\Constants;
use App\Services\FcmSender;
use App\Services\PushNotifications;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\DB;

class SendPush implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public $tries = 7;
    public $timeout = 40;
    public $backoff = [5, 15, 60, 120, 300, 600];

    public function __construct(public int $session, public array $data)
    {
        $this->onConnection('push');
        $this->onQueue(in_array($data['kind'], ['chat', 'room_chat'], true) ? 'chats' : 'push');
    }

    public function handle(FcmSender $sender): void
    {
        $data = $this->data;
        if (isset($data['batch'])) {
            // Freeze this batch before delivery. Later activity starts a new window.
            DB::table('push_events')->where('id', $data['batch'])->update(['event_key' => null]);
        }
        $device = PushNotifications::devices()->where('d.session_id', $this->session)
            ->first(['d.token', 'd.user_id', 'u.block_user_ids']);
        if (!$device) {
            return;
        }
        $owner = (int) $device->user_id;
        $blocked = array_map('intval', explode(',', (string) $device->block_user_ids));
        $target = (int) ($data['target_id'] ?? 0);
        $title = $data['title'] ?? 'SOlO';
        $body = $data['body'] ?? '';
        if (isset($data['activity']) && !DB::table('saved_notifications')
            ->where('id', $data['activity'])->where('my_user_id', $owner)->exists()) {
            return;
        }
        if (isset($data['batch'])) {
            $people = DB::table('saved_notifications as n')->join('users as a', 'a.id', '=', 'n.user_id')
                ->join('push_activity as p', 'p.notification_id', '=', 'n.id')
                ->where('p.event_id', $data['batch'])->where('n.my_user_id', $owner)
                ->whereNotIn('a.id', $blocked)->where('a.is_block', 0)
                ->distinct()->get(['a.id', 'a.full_name', 'a.block_user_ids'])
                ->reject(fn ($a) => in_array($owner, array_map('intval', explode(',', (string) $a->block_user_ids)), true));
            if (!$people->count() || !DB::table('posts')->where('id', $target)->where('user_id', $owner)->exists()) {
                return;
            }
            $who = $people->count() === 1 ? ($people->first()->full_name ?: 'Someone') : $people->count().' people';
            $body = $who.($data['type'] === Constants::notificationTypePostLike
                ? ' liked your post.' : ' commented on your post.');
        } elseif (isset($data['actor'])) {
            $actor = DB::table('users')->where('id', $data['actor'])->where('is_block', 0)->first();
            if (!$actor || in_array((int) $actor->id, $blocked, true) ||
                in_array($owner, array_map('intval', explode(',', (string) $actor->block_user_ids)), true)) {
                return;
            }
            $name = $actor->full_name ?: 'Someone';
            if ($data['kind'] === 'chat') {
                $title = $name;
            } elseif ($data['kind'] === 'room_chat') {
                $member = PushNotifications::members($target)->where('user_id', $owner)->first();
                if (!$member || $member->is_mute || !PushNotifications::members($target)->where('user_id', $actor->id)->exists()) {
                    return;
                }
                $title = DB::table('rooms')->where('id', $target)->value('title');
                if (!$title) {
                    return;
                }
                $body = "$name: $body";
            } else {
                $body = $name.match ($data['type']) {
                    Constants::notificationTypeFollow => ' started following you.',
                    Constants::notificationTypeInviteRoom => ' invited you to a room.',
                    Constants::notificationTypeAcceptInvitationRoom => ' accepted your room invitation.',
                    Constants::notificationTypejoinRoom => ' requested to join your room.',
                    Constants::notificationTypeDirectjoinRoom => ' joined your room.',
                    Constants::notificationTypeAcceptRoomRequest => ' approved your room request.',
                    Constants::notificationTypeReelLike => ' liked your Reel.',
                    Constants::notificationTypeAddReelComment => ' commented on your Reel.',
                };
            }
        }
        $routing = array_intersect_key($data, array_flip(['event_id', 'kind', 'target_id', 'conversation_id']));
        $routing['recipient_id'] = $owner;
        if (!$sender->send($device->token, $title, $body, $routing)) {
            DB::table('push_devices')->where('session_id', $this->session)->where('token', $device->token)->delete();
        }
    }
}
