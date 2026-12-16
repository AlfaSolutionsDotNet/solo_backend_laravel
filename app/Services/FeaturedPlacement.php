<?php

namespace App\Services;

use App\Models\Post;
use Illuminate\Support\Facades\DB;

class FeaturedPlacement
{
    private const PRICES = ['city' => 100, 'state' => 500, 'country' => 1000, 'world' => 2000];

    public static function price(string $scopes): int
    {
        $levels = explode(',', $scopes);
        abort_if(array_diff($levels, array_keys(self::PRICES)) || count(array_unique($levels)) !== count($levels),
            422, 'Invalid placement levels.');
        return array_sum(array_intersect_key(self::PRICES, array_flip($levels)));
    }

    public static function eligible(int $userId, int $postId, string $scopes): Post
    {
        $post = Post::where('user_id', $userId)->where('is_restricted', 0)
            ->whereHas('user', fn ($q) => $q->where('is_block', 0))
            ->whereHas('content', fn ($q) => $q->whereIn('content_type', [0, 1]))
            ->lockForUpdate()->find($postId);
        abort_unless($post && filled($post->interest_ids), 422, 'Choose a public photo or video with a category.');
        foreach (explode(',', $scopes) as $scope) {
            abort_if($scope !== 'world' && blank($post->$scope), 422, "This post has no $scope location.");
        }
        return $post;
    }

    public static function activate(int $userId, int $postId, object $intent): Post
    {
        $meta = $intent->metadata;
        $scopes = $meta->solo_scopes ?? '';
        abort_unless($intent->status === 'succeeded' && $intent->currency === 'usd'
            && ($meta->solo_purpose ?? null) === 'featured_post'
            && ($meta->solo_user_id ?? null) === (string) $userId
            && ($meta->solo_post_id ?? null) === (string) $postId
            && $intent->amount_received === self::price($scopes), 409, 'Payment could not be confirmed.');

        return DB::transaction(function () use ($userId, $postId, $intent, $scopes) {
            $post = self::eligible($userId, $postId, $scopes);
            $existing = DB::table('featured_placements')->where('payment_intent', $intent->id)->first();
            if ($existing) {
                abort_unless($existing->post_id == $postId && $existing->expires_at > now()->toDateTimeString()
                    && $post->is_paid, 409, 'Placement expired.');
                return $post;
            }
            $expires = now()->addHours(24);
            DB::table('featured_placements')->insert([
                'payment_intent' => $intent->id, 'post_id' => $postId,
                'scopes' => $scopes, 'expires_at' => $expires,
            ]);
            $post->is_paid = true;
            $post->featured_until = $expires;
            $post->saveOrFail();
            return $post->refresh();
        });
    }
}
