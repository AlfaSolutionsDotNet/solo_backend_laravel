<?php

namespace App\Http\Controllers;

use App\Models\Post;
use App\Models\Reel;
use App\Models\Room;
use App\Models\RoomUser;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ShareLinkController extends Controller
{
    public function create(Request $request)
    {
        $data = $request->validate([
            'type' => 'required|in:post,profile,reel',
            'id' => 'required|integer|min:1',
            'compact' => 'sometimes|boolean',
        ]);
        if (!$this->target($data['type'], (int) $data['id'])) {
            return response()->json(['message' => 'This item is no longer available to share.'], 404);
        }

        return $this->issue($data['type'], (int) $data['id'], $request->boolean('compact'));
    }

    public function createRoom(Request $request)
    {
        $data = $request->validate(['id' => 'required|integer|min:1']);
        $id = (int) $data['id'];
        if (!$this->target('room', $id)) {
            return response()->json(['message' => 'This room is unavailable to share.'], 404);
        }
        if (!RoomUser::where('room_id', $id)->where('user_id', $request->user()->id)
            ->whereIn('type', [2, 3, 5])->exists()) {
            return response()->json(['message' => 'Join this room before sharing it.'], 403);
        }

        return $this->issue('room', $id, true);
    }

    private function issue(string $type, int $id, bool $compact)
    {
        if ($compact && Schema::hasTable('share_links')) {
            $token = $this->compactToken($type, $id);

            return response()->json(['token' => $token], 201);
        }

        $encrypted = Crypt::encryptString('solo-share:1:'.$type.':'.$id);
        $token = rtrim(strtr($encrypted, '+/', '-_'), '=');

        return response()->json(['token' => $token], 201);
    }

    public function resolve(string $token)
    {
        $share = $this->read($token);
        if ($share === null) {
            return response()->json(['message' => 'This share link is no longer available.'], 404);
        }

        return response()->json(['type' => $share['type'], 'id' => $share['id']])
            ->header('Cache-Control', 'no-store');
    }

    public function show(string $token)
    {
        $share = $this->read($token);
        $title = 'Link unavailable';
        $description = 'This item may have been removed.';
        $previewImage = null;
        $isProfile = false;
        if ($share !== null) {
            $target = $share['target'];
            $isProfile = $share['type'] === 'profile';
            $previewImage = $this->previewImage($share['type'], $target);
            $title = match ($share['type']) {
                'profile' => (trim((string) $target->full_name) ?: 'Profile').' on SOLO',
                'reel' => 'Reel on SOLO',
                'room' => (trim((string) $target->title) ?: 'Room').' on SOLO',
                default => 'Post on SOLO',
            };
            $caption = trim(strip_tags((string) ($target->desc ?? $target->description ?? '')));
            $description = $caption !== '' ? Str::limit($caption, 140) : 'Open in the SOLO app.';
        }

        return response()->view('opaque-share', [
            'title' => $title,
            'description' => $description,
            'previewImage' => $previewImage,
            'isProfile' => $isProfile,
            'openUrl' => $share !== null ? 'solo://open/share/'.$token : null,
            'appStoreUrl' => config('services.solo_share.app_store_url'),
        ], $share === null ? 404 : 200)->header('Cache-Control', 'no-store');
    }

    private function previewImage(string $type, $target): ?string
    {
        if ($type === 'post') {
            // Images preview themselves. For video and audio, use their image thumbnail.
            $content = $target->content()->orderBy('id')->get(['content_type', 'content', 'thumbnail']);
            foreach ($content as $item) {
                $image = $this->publicMediaUrl($item->thumbnail)
                    ?? ((int) $item->content_type === 0 ? $this->publicMediaUrl($item->content) : null);
                if ($image !== null) {
                    return $image;
                }
            }
            return null;
        }

        return $this->publicMediaUrl(match ($type) {
            'profile' => $target->profile,
            'room' => $target->photo,
            default => $target->thumbnail,
        });
    }

    private function publicMediaUrl(?string $value): ?string
    {
        $value = trim($value ?? '');
        if ($value === '' || str_starts_with($value, '//')) {
            return null;
        }
        $parts = parse_url($value);
        if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $path = $parts['path'] ?? '';
        if (str_starts_with($path, '/storage/uploads/')
            && (!isset($parts['host']) || $parts['host'] === request()->getHost())) {
            $uploadBase = config('filesystems.public_upload_base_url') ?: url('storage');
            $value = rtrim($uploadBase, '/').substr($path, strlen('/storage'));
            if (isset($parts['query'])) {
                $value .= '?'.$parts['query'];
            }
            $parts = parse_url($value) ?: [];
        }
        if (!isset($parts['scheme']) && !isset($parts['host'])) {
            $value = url(ltrim($value, '/'));
            $parts = parse_url($value) ?: [];
        }
        if (!in_array($parts['scheme'] ?? null, ['http', 'https'], true) || empty($parts['host'])) {
            return null;
        }

        return $value;
    }

    private function compactToken(string $type, int $id): string
    {
        $key = ['target_type' => $type, 'target_id' => $id];
        $query = DB::table('share_links')->where($key);
        if (($existing = $query->value('token')) !== null) {
            return $existing;
        }

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $token = strtr(base64_encode(random_bytes(12)), '+/', '-_');
            if (DB::table('share_links')->insertOrIgnore($key + ['token' => $token])) {
                return $token;
            }

            // A concurrent request may have created this item's link first.
            if (($existing = $query->value('token')) !== null) {
                return $existing;
            }
        }

        throw new \RuntimeException('Unable to allocate a share link.');
    }

    private function read(string $token): ?array
    {
        if (preg_match('/\A[A-Za-z0-9_-]{16}\z/', $token)) {
            if (!Schema::hasTable('share_links')) {
                return null;
            }
            $row = DB::table('share_links')->where('token', $token)->first();
            // Some MySQL collations ignore case, but share tokens are case-sensitive.
            if (!$row || !hash_equals($row->token, $token)) {
                return null;
            }
            $link = ['type' => $row->target_type, 'id' => (int) $row->target_id];
        } else {
            $link = $this->legacyTarget($token);
            if ($link === null) {
                return null;
            }
        }

        $target = $this->target($link['type'], $link['id']);
        return $target ? $link + ['target' => $target] : null;
    }

    private function legacyTarget(string $token): ?array
    {
        if (!preg_match('/\A[A-Za-z0-9_-]{32,512}\z/', $token)) {
            return null;
        }
        try {
            $payload = Crypt::decryptString(strtr($token, '-_', '+/'));
        } catch (DecryptException $e) {
            return null;
        }

        if (!preg_match('/\Asolo-share:1:(post|profile|reel|room):([1-9][0-9]*)\z/', $payload, $parts)) {
            return null;
        }

        return ['type' => $parts[1], 'id' => (int) $parts[2]];
    }

    private function target(string $type, int $id)
    {
        if ($type === 'profile') {
            return User::where('is_block', 0)->find($id, ['id', 'full_name', 'profile']);
        }

        if ($type === 'room') {
            return Room::where('is_private', 0)
                ->whereHas('user', fn ($user) => $user->where('is_block', 0))
                ->find($id, ['id', 'title', 'desc', 'photo']);
        }

        if ($type === 'reel') {
            return Reel::whereHas('user', fn ($user) => $user->where('is_block', 0))
                ->find($id, ['id', 'description', 'thumbnail']);
        }

        return Post::where('is_restricted', 0)
            ->whereHas('user', fn ($user) => $user->where('is_block', 0))
            ->find($id, ['id', 'desc']);
    }
}
