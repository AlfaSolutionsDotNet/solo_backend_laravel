<?php

namespace App\Http\Controllers;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ChatPresenceController extends Controller
{
    public function update(Request $request)
    {
        $data = $request->validate(['online' => 'required|boolean']);
        $actor = $request->user();
        DB::table('chat_presence')->upsert([[
            'session_id' => $actor->currentAccessToken()->id,
            'user_id' => $actor->id,
            'last_seen_at' => now(),
            'online' => (bool) $data['online'],
        ]], ['session_id'], ['last_seen_at', 'online']);

        return response()->noContent();
    }

    public function show(Request $request, int $user)
    {
        $actor = $request->user();
        $peer = User::where('is_block', 0)->find($user);
        if (!$peer || in_array((string) $user, explode(',', $actor->block_user_ids ?? ''), true)
            || in_array((string) $actor->id, explode(',', $peer->block_user_ids ?? ''), true)) {
            abort(404);
        }

        $rows = DB::table('chat_presence')->where('chat_presence.user_id', $user);
        $lastSeen = (clone $rows)->max('last_seen_at');
        $online = $rows->join('personal_access_tokens', 'personal_access_tokens.id', '=', 'chat_presence.session_id')
            ->where('chat_presence.online', true)
            ->where('chat_presence.last_seen_at', '>=', now()->subSeconds(65))
            ->exists();

        return response()->json([
            'online' => $online,
            'last_seen_at' => $lastSeen ? Carbon::parse($lastSeen)->toIso8601String() : null,
        ])->header('Cache-Control', 'no-store');
    }
}
