<?php

namespace App\Services;

use App\Models\FollowingList;
use App\Models\Post;
use App\Models\Reel;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ReelTimeline
{
    public static function page(User $viewer, bool $following, int $limit, ?string $cursor): array
    {
        $blocked = array_filter(explode(',', $viewer->block_user_ids ?? ''));
        $direct = Reel::query()->whereNotNull('content')->where('content', '<>', '');
        $videos = function ($query) {
            $query->whereNotNull('content')->where('content', '<>', '')
                ->where(function ($media) {
                    $media->where('content_type', 1);
                    // Older video uploads can have an image type and a video URL.
                    $media->orWhereRaw('LOWER(content) REGEXP ?', [
                        '^[^?#]*[.](mp4|mov|avi|mkv|wmv|m4v|webm|3gp|mpeg|mpg)([?#]|$)',
                    ]);
                });
        };
        $posts = Post::query()->where('is_restricted', 0)->whereHas('content', $videos);
        foreach ([$direct, $posts] as $query) {
            $query->whereNotNull('created_at')->whereNotIn('user_id', $blocked)
                ->whereRelation('user', 'is_block', 0);
            if ($following) {
                $query->whereIn('user_id', FollowingList::select('user_id')->where('my_user_id', $viewer->id));
            }
        }

        // Page a single stream of keys. IDs can overlap across the two tables.
        $keys = (clone $direct)->selectRaw('created_at, id, 0 as from_post')->toBase()
            ->unionAll((clone $posts)->selectRaw('created_at, id, 1 as from_post')->toBase());
        $page = DB::query()->fromSub($keys, 'timeline')
            ->orderByDesc('created_at')->orderByDesc('id')->orderByDesc('from_post')
            ->cursorPaginate($limit, ['*'], 'cursor', $cursor);

        $rows = $page->getCollection();
        $reels = $direct->with('user')->whereIn('id', $rows->where('from_post', 0)->pluck('id'))->get();
        $videosFromPosts = $posts->with(['user', 'content' => $videos])
            ->whereIn('id', $rows->where('from_post', 1)->pluck('id'))->get();
        if ($reels->isNotEmpty()) {
            Reel::processReels($reels, $viewer->id);
        }
        if ($videosFromPosts->isNotEmpty()) {
            Post::processPosts($videosFromPosts, $viewer->id);
        }
        $items = [$reels->keyBy('id'), $videosFromPosts->keyBy('id')];
        $data = [];
        foreach ($rows as $row) {
            $item = $items[$row->from_post]->get($row->id);
            if ($item) {
                $data[] = ['source' => $row->from_post ? 'post' : 'reel', 'item' => $item];
            }
        }
        return ['status' => true, 'data' => $data, 'next_cursor' => $page->nextCursor()?->encode()];
    }
}
