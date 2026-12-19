<?php

namespace Tests\Feature;

use App\Http\Controllers\PostController;
use App\Models\Post;
use App\Services\FeaturedPlacement;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ExploreFeaturedSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.foreign_key_constraints' => false]);
        DB::purge('sqlite');
        $db = DB::connection();
        $db->getPdo()->sqliteCreateFunction('FIND_IN_SET', function ($id, $list) {
            return in_array((string) $id, explode(',', (string) $list), true) ? 1 : 0;
        }, 2);
        $db->statement('CREATE TABLE users (id INTEGER PRIMARY KEY, is_block INTEGER, block_user_ids TEXT)');
        $db->statement('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, `desc` TEXT, tags TEXT, interest_ids TEXT, is_restricted INTEGER, is_paid INTEGER, likes_count INTEGER DEFAULT 0, comments_count INTEGER DEFAULT 0, city TEXT, state TEXT, country TEXT, zip_code TEXT, created_at TEXT, updated_at TEXT)');
        foreach (['link_preview_json', 'latitude', 'longitude', 'cta', 'external_link'] as $column) {
            DB::statement("ALTER TABLE posts ADD COLUMN $column TEXT");
        }
        $db->statement('CREATE TABLE post_contents (id INTEGER PRIMARY KEY, post_id INTEGER, content_type INTEGER)');
        (require database_path('migrations/2026_12_15_000000_add_featured_placements.php'))->up();
        $db->insert("INSERT INTO users VALUES (1, 0, ''), (2, 0, '')");
        Carbon::setTestNow(Carbon::parse('2026-11-26 12:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_post_ctas_accept_subdomains_on_publish_and_edit(): void
    {
        $controller = new PostController();
        $publish = fn ($link) => $controller->addPost(new Request([
            'user_id' => 2, 'desc' => 'Travel', 'cta' => 'Visit', 'external_link' => $link,
        ]))->getData(true);

        foreach ([
            'https://cafe.hardrock.com/london/',
            'https://travel.state.gov/en/international-travel/travel-advisories/germany.html',
            'https://shop.example.com/visit?next=https://example.org/order#details',
        ] as $url) {
            foreach ([$url, substr($url, 8)] as $link) {
                $created = $publish($link);
                $this->assertTrue($created['status'], $link);
                $post = Post::findOrFail($created['data']['id']);
                $this->assertSame($link, $post->external_link);
                $request = new Request(['external_link' => $url]);
                $request->setUserResolver(fn () => (object) ['id' => 2]);
                $this->assertTrue($controller->updatePost($request, $post)->getData(true)['status']);
                $this->assertSame($url, $post->fresh()->external_link);
            }
        }
        foreach (['javascript:alert(1)', 'ftp://example.org', 'https://a b.com', 'https://user@example.com', 'no-domain'] as $link) {
            $this->assertFalse($publish($link)['status'], $link);
        }
    }

    public function test_full_caption_survives_publish_edit_feature_and_keyword_search(): void
    {
        $controller = new PostController();
        $caption = str_repeat('x', 552).' 🧑🏽‍🚀quartz';
        $this->assertSame(560, grapheme_strlen($caption));
        $publish = fn ($text) => $controller->addPost(new Request(['user_id' => 2, 'desc' => $text]))->getData(true);
        $this->assertFalse($publish($caption.'x')['status']);
        $created = $publish($caption);
        $this->assertTrue($created['status']);
        $this->assertSame($caption, $created['data']['desc']);
        $id = $created['data']['id'];
        DB::table('post_contents')->insert(['id' => 1, 'post_id' => $id, 'content_type' => 0]);
        DB::table('posts')->where('id', $id)->update(['is_restricted' => 0]);
        $search = fn ($word) => $controller->explorePosts(new Request([
            'user_id' => 1, 'limit' => 4, 'keyword' => $word,
        ]))->getData(true)['data'];
        $this->assertSame($caption, $search('quartz')[0]['desc']);

        $edit = function ($text, $owner = 2) use ($controller, $id) {
            $request = new Request(['desc' => $text]);
            $request->setUserResolver(fn () => (object) ['id' => $owner]);
            return $controller->updatePost($request, Post::findOrFail($id));
        };
        DB::table('posts')->where('id', $id)->update(['is_paid' => 1]);
        $updated = str_replace('quartz', 'cobalt', $caption);
        $this->assertSame(403, $edit($updated, 1)->getStatusCode());
        $this->assertFalse($edit($updated.'x')->getData(true)['status']);
        $this->assertSame($caption, Post::findOrFail($id)->desc);
        $this->assertTrue($edit($updated)->getData(true)['status']);
        $this->assertSame($updated, Post::findOrFail($id)->desc);
        $this->assertSame([], $search('quartz'));
        $match = $search('COBALT')[0];
        $this->assertSame($updated, $match['desc']);
        $this->assertTrue($match['is_paid']);
    }

    public function test_featured_and_ordinary_captions_share_scope_and_chronological_pagination(): void
    {
        // Featured #3 is active; #1 has expired; #2 and #4 are ordinary.
        $this->insertPost(1, 1, '2026-11-24 12:00:00');
        $this->insertPost(2, 0, '2026-11-26 08:00:00');
        $this->insertPost(3, 1, '2026-11-26 10:00:00');
        $this->insertPost(4, 0, '2026-11-26 11:00:00');
        $this->insertPost(5, 1, '2026-11-26 11:30:00', 'Other');
        $this->insertPost(6, 1, '2026-11-26 11:45:00', 'Boston', '8');
        $this->insertPost(7, 1, '2026-11-26 11:50:00', 'Boston', '7', 1);
        $this->insertPost(8, 0, '2026-11-23 12:00:00');

        $params = ['user_id' => 1, 'limit' => 4, 'start' => 0,
            'keyword' => 'QuArTz', 'city' => 'Boston', 'interest_ids' => [7]];
        $response = (new PostController())->explorePosts(new Request($params))->getData(true);
        $this->assertTrue($response['status']);
        $this->assertSame([4, 3, 2, 1], array_column($response['data'], 'id'));
        $this->assertEquals([false, true, false, false], array_column($response['data'], 'is_paid'));

        $params['start'] = 4;
        $next = (new PostController())->explorePosts(new Request($params))->getData(true);
        $this->assertSame([8], array_column($next['data'], 'id'));

        Carbon::setTestNow(Carbon::parse('2026-11-28 12:00:00'));
        $params['start'] = 0;
        $expired = (new PostController())->explorePosts(new Request($params))->getData(true);
        $this->assertSame([4, 3, 2, 1], array_column($expired['data'], 'id'));
        $this->assertEquals([false, false, false, false], array_column($expired['data'], 'is_paid')); 
    }

    public function test_unfiltered_explore_ranks_by_engagement_and_filtered_placements_match_post_categories(): void
    {
        $this->insertPost(1, 1, '2026-11-26 11:00:00', 'Boston', '7,12');
        $this->insertPost(2, 0, '2026-11-26 10:00:00', 'Boston', '2');
        $this->insertPost(3, 0, '2026-11-26 09:00:00', 'London', '7');
        DB::table('posts')->whereIn('id', [2, 3])->update(['likes_count' => 50]);
        DB::table('posts')->where('id', 2)->update(['comments_count' => 10]);
        $params = ['user_id' => 1, 'limit' => 4, 'include_squares' => 1];
        $fetch = fn ($filters) => (new PostController())->explorePosts(new Request($filters + $params))->getData(true);
        $main = $fetch([]);
        $this->assertSame([], $main['squares']);
        $this->assertSame([2, 3, 1], array_column($main['popular'], 'id'));
        $this->assertSame([1, 2, 3], array_column($main['data'], 'id'));
        foreach ([['7'], ['12'], ['2', '12']] as $ids) {
            $this->assertSame([1], array_column($fetch(['interest_ids' => $ids])['squares'], 'id'));
        }
        $other = $fetch(['city' => 'Boston', 'interest_ids' => ['2']]);
        $this->assertSame([], $other['squares']);
        $this->assertSame([2], array_column($other['popular'], 'id'));
        $this->assertSame([2], array_column($other['data'], 'id'));
        $this->assertSame([], $fetch(['city' => 'London', 'interest_ids' => [7]])['squares']);
    }

    public function test_activation_is_scoped_idempotent_and_lasts_24_hours_from_confirmation(): void
    {
        $this->insertPost(1, 0, '2026-11-20 12:00:00');
        $this->insertPost(2, 0, '2026-11-26 11:00:00');
        $this->insertPost(3, 0, '2026-11-24 11:00:00');
        DB::table('posts')->where('id', 3)->update(['likes_count' => 100]);
        $intent = (object) [
            'id' => 'pi_test', 'status' => 'succeeded', 'currency' => 'usd', 'amount_received' => 2100,
            'metadata' => (object) ['solo_user_id' => '2', 'solo_post_id' => '1',
                'solo_purpose' => 'featured_post', 'solo_scopes' => 'city,world'],
        ];
        $params = ['user_id' => 1, 'limit' => 4, 'start' => 0, 'include_squares' => 1];
        $fetch = fn ($filters) => (new PostController())->explorePosts(new Request($filters + $params))->getData(true);
        $this->assertSame([], $fetch([])['squares']);
        $this->assertSame(3, $fetch([])['popular'][0]['id']);
        $post = FeaturedPlacement::activate(2, 1, $intent);
        $this->assertTrue($post->is_paid);
        $this->insertPost(4, 0, '2026-11-23 11:00:00', 'Other');
        $this->insertPost(5, 0, '2026-11-22 11:00:00', 'Other');
        $this->assertSame([2, 3, 4, 5], array_column($fetch([])['data'], 'id'));
        $this->assertSame(1, $fetch(['start' => 4])['data'][0]['id']);
        $this->assertSame([], $fetch(['start' => 4])['squares']);
        $this->assertSame([], $fetch([])['squares']);
        $this->assertSame(3, $fetch([])['popular'][0]['id']);
        $this->assertSame(1, $fetch(['interest_ids' => [7]])['squares'][0]['id']);
        $this->assertSame(1, $fetch(['city' => 'Boston'])['squares'][0]['id']);
        $this->assertSame([], $fetch(['city' => 'London'])['squares']);
        $this->assertSame([], $fetch(['interest_ids' => [8]])['squares']);
        DB::table('posts')->update(['state' => 'MA']);
        $this->assertSame([], $fetch(['state' => 'MA'])['squares']);
        $city = ['city' => 'Boston', 'interest_ids' => [7]];
        Carbon::setTestNow('2026-11-27 11:59:59');
        $again = FeaturedPlacement::activate(2, 1, $intent);
        $this->assertEquals($post->featured_until, $again->featured_until);
        $this->assertSame(1, $fetch($city)['squares'][0]['id']);
        Carbon::setTestNow('2026-11-27 12:00:00');
        $this->assertSame([], $fetch($city)['squares']);
        $search = $fetch($city + ['keyword' => 'quartz', 'limit' => 5]);
        $this->assertSame([2, 3, 1], array_column($search['data'], 'id'));
        $this->assertFalse($search['data'][2]['is_paid']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        FeaturedPlacement::activate(2, 1, $intent);
    }

    public function test_all_purchased_levels_match_picker_paths_and_phone_abbreviations(): void
    {
        $levels = ['world' => 2000, 'country' => 1000, 'state' => 500, 'city' => 100];
        $expected = array_fill_keys(array_keys($levels), []);
        for ($mask = 1; $mask <= 15; $mask++) {
            $this->insertPost($mask, 0, '2026-11-20 11:00:00', ' Boston ');
            DB::table('posts')->where('id', $mask)->update([
                'country' => ['United States of America', 'US', 'United States'][$mask % 3],
                'state' => $mask % 2 ? ' MA ' : 'Massachusetts',
            ]);
            $scopes = [];
            foreach (array_keys($levels) as $bit => $level) {
                if ($mask & (1 << $bit)) {
                    $expected[$level][] = $mask;
                    $scopes[] = $level;
                }
            }
            FeaturedPlacement::activate(2, $mask, (object) [
                'id' => 'pi_scope_'.$mask, 'status' => 'succeeded', 'currency' => 'usd',
                'amount_received' => array_sum(array_intersect_key($levels, array_flip($scopes))),
                'metadata' => (object) ['solo_user_id' => '2', 'solo_post_id' => (string) $mask,
                    'solo_purpose' => 'featured_post', 'solo_scopes' => implode(',', $scopes)],
            ]);
        }
        $params = ['user_id' => '1', 'limit' => '4', 'start' => '0', 'include_squares' => '1',
            'interest_ids' => ['7']];
        $country = ['country' => 'United States', 'countryIso' => 'US'];
        $state = $country + ['state' => 'Massachusetts', 'stateIso' => 'MA'];
        $city = $state + ['city' => 'boston'];
        $fetch = fn ($filters) => (new PostController())->explorePosts(new Request($filters + $params))->getData(true);
        foreach (['world' => [], 'country' => $country, 'state' => $state, 'city' => $city] as $level => $filters) {
            $response = $fetch($filters);
            $this->assertEqualsCanonicalizing($expected[$level], array_column($response['squares'], 'id'), $level);
            $this->assertSame(4, count($response['data']));
            $this->assertSame([], $fetch(['interest_ids' => ['8']] + $filters)['squares']);
        }
        $this->assertSame([], $fetch(['city' => 'Cambridge'] + $state)['squares']);
        $this->assertSame([], $fetch(['state' => 'New York', 'stateIso' => 'NY'] + $country)['squares']);
        $this->assertSame([], $fetch(['country' => 'Canada', 'countryIso' => 'CA'] + $state)['data']);
        $this->assertSame([15, 14, 13, 12], array_column($fetch(['keyword' => 'quartz'] + $city)['data'], 'id'));
        Carbon::setTestNow('2026-11-27 12:00:00');
        foreach ([[], $country, $state, $city] as $filters) {
            $this->assertSame([], $fetch($filters)['squares']);
            $this->assertCount(4, $fetch($filters)['data']);
        }
    }

    public function test_signed_payment_notification_recovers_an_interrupted_checkout_once(): void
    {
        $this->insertPost(1, 0, '2026-11-20 12:00:00');
        config(['services.stripe.featured_webhook_secret' => 'test_secret']);
        $body = json_encode(['type' => 'payment_intent.succeeded', 'object' => 'event',
            'data' => ['object' => ['object' => 'payment_intent', 'id' => 'pi_test',
                'status' => 'succeeded', 'currency' => 'usd', 'amount_received' => 100,
                'metadata' => ['solo_user_id' => '2', 'solo_post_id' => '1',
                    'solo_purpose' => 'featured_post', 'solo_scopes' => 'city']]]]);
        $time = time();
        $signature = 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$body, 'test_secret');
        $send = fn ($header) => $this->call('POST', '/api/stripe/featured', [], [], [],
            ['HTTP_STRIPE_SIGNATURE' => $header, 'CONTENT_TYPE' => 'application/json'], $body);
        $send('invalid')->assertStatus(400);
        $this->assertSame(0, DB::table('featured_placements')->count());
        $send($signature)->assertNoContent();
        $send($signature)->assertNoContent();
        $this->assertSame(1, DB::table('featured_placements')->count());
        $this->assertSame(1, DB::table('posts')->where('id', 1)->value('is_paid'));
    }

    public function test_mismatched_checkout_modes_stop_before_contacting_stripe(): void
    {
        $this->insertPost(1, 0, '2026-11-26 10:00:00');
        config(['services.stripe.secret' => 'sk_test_fixture']);
        $request = Request::create('/api/createPaymentSheet', 'POST', [
            'post_id' => 1, 'purpose' => 'featured_post', 'scopes' => 'city',
            'amount' => '1.0', 'stripe_mode' => 'live',
        ]);
        $request->setUserResolver(fn () => (object) ['id' => 2]);
        $response = (new \App\Http\Controllers\StripePaymentController())->createPaymentSheet($request);
        $this->assertSame(409, $response->status());
        $this->assertSame('stripe_mode_mismatch', $response->getData()->code);
        $this->assertSame(0, DB::table('featured_placements')->count());
    }

    public function test_underpayment_never_activates_a_post(): void
    {
        $this->insertPost(1, 0, '2026-11-26 10:00:00');
        $intent = (object) [
            'id' => 'pi_test', 'status' => 'succeeded', 'currency' => 'usd', 'amount_received' => 100,
            'metadata' => (object) ['solo_user_id' => '2', 'solo_post_id' => '1',
                'solo_purpose' => 'featured_post', 'solo_scopes' => 'world'],
        ];
        try {
            FeaturedPlacement::activate(2, 1, $intent);
            $this->fail('Underpayment was accepted');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertSame(0, DB::table('featured_placements')->count());
    }

    private function insertPost(int $id, int $paid, string $createdAt, string $city = 'Boston', string $category = '7', int $restricted = 0): void
    {
        DB::insert('INSERT INTO posts (id, user_id, `desc`, tags, interest_ids, is_restricted, is_paid, city, created_at) VALUES (?, 2, ?, ?, ?, ?, ?, ?, ?)',
            [$id, 'Distinctive quartz caption', '', $category, $restricted, $paid, $city, $createdAt]);
        DB::insert('INSERT INTO post_contents VALUES (?, ?, 0)', [$id, $id]);
    }
}
