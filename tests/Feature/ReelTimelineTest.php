<?php

namespace Tests\Feature;

use App\Http\Controllers\ReelController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReelTimelineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        DB::connection()->getPdo()->sqliteCreateFunction('regexp',
            fn ($pattern, $value) => preg_match('~'.$pattern.'~', (string) $value), 2);
        DB::connection()->getPdo()->exec("
            CREATE TABLE users (id INTEGER PRIMARY KEY, is_block INTEGER, block_user_ids TEXT);
            CREATE TABLE reels (id INTEGER PRIMARY KEY, user_id INTEGER, content TEXT, created_at TEXT, music_id INTEGER);
            CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, created_at TEXT, is_restricted INTEGER);
            CREATE TABLE post_contents (id INTEGER PRIMARY KEY, post_id INTEGER, content_type INTEGER, content TEXT);
            CREATE TABLE following_lists (my_user_id INTEGER, user_id INTEGER);
            CREATE TABLE likes (user_id INTEGER, reel_id INTEGER, post_id INTEGER);
            CREATE TABLE comments (user_id INTEGER, post_id INTEGER);
            CREATE TABLE reel_comments (reel_id INTEGER);
            CREATE TABLE musics (id INTEGER PRIMARY KEY);
            INSERT INTO users VALUES (1,0,'4'), (2,0,''), (3,0,''), (4,0,''), (5,1,'');
            INSERT INTO following_lists VALUES (1,2), (1,4), (1,5);
            INSERT INTO likes VALUES (1,null,3), (1,2,null);
            INSERT INTO reels VALUES
              (1,2,'old.mp4','2026-12-01 10:00:00',null),
              (2,2,'direct.mp4','2026-12-02 10:00:00',null),
              (3,3,'other.mp4','2026-12-03 10:00:00',null),
              (4,4,'blocked.mp4','2026-12-08 10:00:00',null),
              (5,5,'disabled.mp4','2026-12-09 10:00:00',null);
            INSERT INTO posts VALUES
              (1,2,'2026-12-05 10:00:00',0), (2,2,'2026-12-02 10:00:00',0),
              (3,3,'2026-12-04 10:00:00',0), (4,4,'2026-12-06 10:00:00',0),
              (5,5,'2026-12-06 10:00:00',0), (6,2,'2026-12-06 10:00:00',1),
              (7,2,'2026-12-06 10:00:00',0);
            INSERT INTO post_contents VALUES (1,1,1,'new.mp4'), (2,2,0,'legacy.MOV?token=1'),
              (3,3,1,'liked.mp4'), (4,4,1,'blocked.mp4'), (5,5,1,'disabled.mp4'),
              (6,6,1,'restricted.mp4'), (7,7,0,'image.jpg?ref=video.mp4'), (8,1,0,'still.jpg');
        ");
    }

    private function page(int $type, ?string $cursor = null, int $limit = 2): array
    {
        $result = (new ReelController())->fetchReelsOnExplore(new Request([
            'my_user_id' => '1', 'timeline' => '1', 'type' => (string) $type,
            'cursor' => $cursor, 'limit' => (string) $limit,
        ]))->getData(true);
        $this->assertTrue($result['status']);
        return $result;
    }

    private function ids(array $page): array
    {
        return array_map(fn ($row) => $row['source'].$row['item']['id'], $page['data']);
    }

    public function test_newest_first_across_sources_and_pages_even_with_a_new_upload(): void
    {
        $first = $this->page(1);
        $this->assertSame(['post1', 'post3'], $this->ids($first));
        $this->assertCount(1, $first['data'][0]['item']['content']);
        $this->assertSame(1, $first['data'][1]['item']['is_like']);
        DB::insert("INSERT INTO reels VALUES (8,2,'latest.mp4','2026-12-07 10:00:00',null)");
        $second = $this->page(1, $first['next_cursor']);
        $this->assertSame(['reel3', 'post2'], $this->ids($second));
        $third = $this->page(1, $second['next_cursor']);
        $this->assertSame(['reel2', 'reel1'], $this->ids($third));
        $this->assertSame(1, $third['data'][0]['item']['is_like']);
        $this->assertNull($third['next_cursor']);
        $this->assertSame(['reel8', 'post1'], $this->ids($this->page(1)));
    }

    public function test_older_clients_still_receive_flat_direct_reels(): void
    {
        $response = (new ReelController())->fetchReelsOnExplore(new Request([
            'my_user_id' => '1', 'type' => '1', 'start' => '1', 'limit' => '2',
        ]))->getData(true);
        $this->assertSame([2, 1], array_column($response['data'], 'id'));
    }

    public function test_following_excludes_liked_non_followed_posts_and_blocked_accounts(): void
    {
        $this->assertSame(['post1', 'post2', 'reel2', 'reel1'], $this->ids($this->page(0, null, 20)));
        DB::table('following_lists')->delete();
        $this->assertSame([], $this->page(0)['data']);
    }
}
