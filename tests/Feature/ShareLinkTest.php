<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ShareLinkTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'filesystems.public_upload_base_url' => 'https://soloapp.dev/app_backend/storage',
            'app.key' => 'base64:'.base64_encode(str_repeat('t', 32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        (require database_path('migrations/2026_12_05_000000_create_share_links_table.php'))->up();
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('full_name');
            $table->string('profile')->nullable();
            $table->boolean('is_block')->default(false);
        });
        Schema::create('posts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('desc');
            $table->boolean('is_restricted')->default(false);
        });
        Schema::create('reels', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('description');
            $table->string('thumbnail')->nullable();
        });
        Schema::create('post_contents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('post_id');
            $table->integer('content_type');
            $table->string('content');
            $table->string('thumbnail')->nullable();
        });
        DB::table('reels')->insert(['id' => 73, 'user_id' => 42, 'description' => 'An example reel']);
        DB::table('users')->insert(['id' => 42, 'full_name' => 'Example Name']);
        DB::table('posts')->insert(['id' => 73, 'user_id' => 42, 'desc' => 'An example post']);
    }

    public function test_links_are_opaque_and_resolve_to_the_right_target(): void
    {
        foreach (['post' => 73, 'profile' => 42, 'reel' => 73] as $type => $id) {
            $token = $this->issue($type, $id);
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{16}$/', $token);
            $this->assertSame($token, $this->issue($type, $id));
            $this->getJson('/api/share-links/'.$token)->assertOk()
                ->assertExactJson(compact('type', 'id'));
            $this->get('/share/'.$token)->assertOk()
                ->assertSee('solo://open/share/'.$token)
                ->assertSee('Open in SOLO')
                ->assertDontSee('post_id=')
                ->assertDontSee('user_id=')
                ->assertDontSee('reel_id=');
        }
    }

    public function test_removed_restricted_and_blocked_targets_cannot_be_shared_or_opened(): void
    {
        $post = $this->issue('post', 73);
        $profile = $this->issue('profile', 42);
        $reel = $this->issue('reel', 73);
        DB::table('posts')->where('id', 73)->update(['is_restricted' => true]);
        $this->postJson('/api/share-links', ['type' => 'post', 'id' => 73])->assertNotFound();
        $this->getJson('/api/share-links/'.$post)->assertNotFound();
        $this->get('/share/'.$post)->assertNotFound()->assertDontSee('An example post');
        DB::table('posts')->where('id', 73)->update(['is_restricted' => false]);
        DB::table('users')->where('id', 42)->update(['is_block' => true]);
        $this->getJson('/api/share-links/'.$post)->assertNotFound();
        $this->getJson('/api/share-links/'.$profile)->assertNotFound();
        $this->getJson('/api/share-links/'.$reel)->assertNotFound();
        $this->postJson('/api/share-links', ['type' => 'reel', 'id' => 73])->assertNotFound();
        DB::table('users')->where('id', 42)->delete();
        $this->get('/share/'.$profile)->assertNotFound()->assertSee('Link unavailable');
    }

    public function test_tampered_and_unrelated_tokens_cannot_be_resolved(): void
    {
        $token = $this->issue('profile', 42);
        $modified = ($token[0] === 'A' ? 'B' : 'A').substr($token, 1);
        $unrelated = rtrim(strtr(Crypt::encryptString('profile:42'), '+/', '-_'), '=');
        $this->getJson('/api/share-links/'.$modified)->assertNotFound();
        $this->getJson('/api/share-links/'.$unrelated)->assertNotFound();
        $this->postJson('/api/share-links', ['type' => 'room', 'id' => 42])->assertUnprocessable();
        $this->get('/share?post_id=73')->assertOk();
    }

    public function test_legacy_links_still_open_before_and_after_the_migration(): void
    {
        $migration = require database_path('migrations/2026_12_05_000000_create_share_links_table.php');
        $migration->down();

        $legacy = $this->issue('reel', 73);
        $this->assertGreaterThan(16, strlen($legacy));
        $this->get('/share/'.$legacy)->assertOk();
        $migration->up();

        $this->getJson('/api/share-links/'.$legacy)->assertOk()
            ->assertExactJson(['type' => 'reel', 'id' => 73]);
        $this->get('/share/'.$legacy)->assertOk();

        $olderAppToken = $this->postJson('/api/share-links', ['type' => 'reel', 'id' => 73])
            ->assertCreated()->json('token');
        $this->assertGreaterThan(16, strlen($olderAppToken));
    }

    public function test_browser_pages_supply_media_previews_without_video_urls(): void
    {
        DB::table('post_contents')->insert([
            ['post_id' => 73, 'content_type' => 1, 'content' => 'https://media.example/video.mp4', 'thumbnail' => null],
            ['post_id' => 73, 'content_type' => 0, 'content' => '/storage/uploads/post.jpg', 'thumbnail' => null],
        ]);
        DB::table('users')->where('id', 42)->update(['profile' => 'https://media.example/avatar.png']);
        DB::table('reels')->where('id', 73)->update(['thumbnail' => 'https://media.example/reel.jpg']);

        $images = [
            'post' => [73, 'https://soloapp.dev/app_backend/storage/uploads/post.jpg'],
            'profile' => [42, 'https://media.example/avatar.png'],
            'reel' => [73, 'https://media.example/reel.jpg'],
        ];
        $tokens = [];
        foreach ($images as $type => [$id, $image]) {
            $tokens[$type] = $this->issue($type, $id);
            $response = $this->get('/share/'.$tokens[$type])->assertOk();
            $response->assertSee('property="og:image" content="'.$image.'"', false)
                ->assertSee('src="'.$image.'"', false)
                ->assertDontSee('https://media.example/video.mp4');
        }
        DB::table('users')->where('id', 42)->update(['is_block' => true]);
        $this->get('/share/'.$tokens['profile'])
            ->assertNotFound()->assertDontSee('https://media.example/avatar.png');
    }

    public function test_joined_members_can_share_public_rooms_without_exposing_private_rooms(): void
    {
        require_once database_path('migrations/2019_12_14_000001_create_personal_access_tokens_table.php');
        (new \CreatePersonalAccessTokensTable())->up();
        Schema::create('rooms', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('admin_id');
            $table->string('title');
            $table->string('desc');
            $table->string('photo')->nullable();
            $table->boolean('is_private')->default(false);
            $table->boolean('is_join_request_enable')->default(true);
        });
        Schema::create('room_users', function (Blueprint $table) {
            $table->unsignedBigInteger('room_id');
            $table->unsignedBigInteger('user_id');
            $table->integer('type');
        });
        Schema::create('interests', function (Blueprint $table) {
            $table->id();
        });
        DB::table('users')->insert(['id' => 43, 'full_name' => 'Viewer']);
        DB::table('rooms')->insert([
            'id' => 3, 'admin_id' => 42, 'title' => 'Trail club', 'desc' => 'Weekend hikes',
            'photo' => 'https://media.example/room.jpg',
        ]);
        DB::table('room_users')->insert(['room_id' => 3, 'user_id' => 42, 'type' => 5]);

        $member = ['Authorization' => 'Bearer '.User::findOrFail(42)->createToken('member', ['mobile'])->plainTextToken];
        $viewer = ['Authorization' => 'Bearer '.User::findOrFail(43)->createToken('viewer', ['mobile'])->plainTextToken];
        $this->postJson('/api/room-share-links', ['id' => 3])->assertUnauthorized();
        $this->postJson('/api/room-share-links', ['id' => 3], $viewer)->assertForbidden();
        $token = $this->postJson('/api/room-share-links', ['id' => 3], $member)
            ->assertCreated()->json('token');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{16}$/', $token);
        $this->getJson('/api/share-links/'.$token)->assertExactJson(['type' => 'room', 'id' => 3]);
        $this->get('/share/'.$token)->assertOk()
            ->assertSee('Trail club on SOLO')->assertSee('https://media.example/room.jpg');
        $this->postJson('/api/fetchRoomDetail', ['room_id' => 3, 'user_id' => 43, 'should_show_member' => 1], $viewer)
            ->assertOk()->assertJsonPath('data.userRoomStatus', 0)
            ->assertJsonPath('data.is_join_request_enable', 1)->assertJsonMissingPath('data.roomUsers');

        DB::table('rooms')->where('id', 3)->update(['is_private' => true]);
        $this->postJson('/api/room-share-links', ['id' => 3], $member)->assertNotFound();
        $this->get('/share/'.$token)->assertNotFound()->assertDontSee('Trail club');
        $this->postJson('/api/fetchRoomDetail', ['room_id' => 3, 'user_id' => 43], $viewer)->assertNotFound();
    }

    private function issue(string $type, int $id): string
    {
        return $this->postJson('/api/share-links', compact('type', 'id') + ['compact' => true])->assertCreated()->json('token');
    }
}
