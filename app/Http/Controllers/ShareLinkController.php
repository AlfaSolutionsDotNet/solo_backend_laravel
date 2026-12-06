<?php

namespace App\Http\Controllers;

use App\Models\Post;
use App\Models\Reel;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

class ShareLinkController extends Controller
{
    public function create(Request $request)
    {
        $data = $request->validate([
            'type' => 'required|in:post,profile,reel',
            'id' => 'required|integer|min:1',
        ]);
        if (!$this->target($data['type'], (int) $data['id'])) {
            return response()->json(['message' => 'This item is no longer available to share.'], 404);
        }

        $encrypted = Crypt::encryptString('solo-share:1:'.$data['type'].':'.$data['id']);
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
        if ($share !== null) {
            $target = $share['target'];
            $title = match ($share['type']) {
                'profile' => (trim((string) $target->full_name) ?: 'Profile').' on SOLO',
                'reel' => 'Reel on SOLO',
                default => 'Post on SOLO',
            };
            $caption = trim(strip_tags((string) ($target->desc ?? $target->description ?? '')));
            $description = $caption !== '' ? Str::limit($caption, 140) : 'Open in the SOLO app.';
        }

        return response()->view('opaque-share', [
            'title' => $title,
            'description' => $description,
            'openUrl' => $share !== null ? 'solo://open/share/'.$token : null,
            'appStoreUrl' => config('services.solo_share.app_store_url'),
        ], $share === null ? 404 : 200)->header('Cache-Control', 'no-store');
    }

    private function read(string $token): ?array
    {
        if (!preg_match('/\A[A-Za-z0-9_-]{32,512}\z/', $token)) {
            return null;
        }
        try {
            $payload = Crypt::decryptString(strtr($token, '-_', '+/'));
        } catch (DecryptException $e) {
            return null;
        }

        if (!preg_match('/\Asolo-share:1:(post|profile|reel):([1-9][0-9]*)\z/', $payload, $parts)) {
            return null;
        }

        $id = (int) $parts[2];
        $target = $this->target($parts[1], $id);

        return $target ? ['type' => $parts[1], 'id' => $id, 'target' => $target] : null;
    }

    private function target(string $type, int $id)
    {
        if ($type === 'profile') {
            return User::where('is_block', 0)->find($id, ['id', 'full_name']);
        }

        if ($type === 'reel') {
            return Reel::whereHas('user', fn ($user) => $user->where('is_block', 0))
                ->find($id, ['id', 'description']);
        }

        return Post::where('is_restricted', 0)
            ->whereHas('user', fn ($user) => $user->where('is_block', 0))
            ->find($id, ['id', 'desc']);
    }
}
