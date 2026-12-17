<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MobileAccessAndPresenceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_block')->default(false);
            $table->boolean('is_moderator')->default(false);
            $table->string('block_user_ids')->nullable();
            $table->timestamps();
        });
        Schema::create('posts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
        });
        Schema::create('admins', function (Blueprint $table) {
            $table->id();
            $table->string('user_name');
            $table->string('user_password');
            $table->integer('user_type');
            $table->timestamps();
        });
        require_once database_path('migrations/2019_12_14_000001_create_personal_access_tokens_table.php');
        (new \CreatePersonalAccessTokensTable())->up();
        (require database_path('migrations/2026_12_05_000100_create_chat_presence_table.php'))->up();
        DB::table('users')->insert([['id' => 1], ['id' => 2]]);
        DB::table('posts')->insert(['id' => 1, 'user_id' => 2]);
    }

    public function test_seventh_profile_interest_matches_rooms_and_randoms(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('interest_ids')->nullable();
            $table->string('bio')->nullable();
        });
        DB::statement('CREATE TABLE rooms (id INTEGER, admin_id INTEGER, interest_ids TEXT, is_private INTEGER, total_member INTEGER)');
        DB::statement('CREATE TABLE room_users (user_id INTEGER, room_id INTEGER)');
        DB::statement('CREATE TABLE settings (setRoomUsersLimit INTEGER)');
        DB::table('settings')->insert(['setRoomUsersLimit' => 10]);
        DB::table('users')->where('id', 2)->update(['bio' => 'Test', 'interest_ids' => '7']);
        foreach ([10, 11] as $id) {
            DB::table('rooms')->insert(['id' => $id, 'admin_id' => 2, 'interest_ids' => '7',
                'is_private' => 0, 'total_member' => 1]);
        }
        $matches = 0;
        DB::connection()->getPdo()->sqliteCreateFunction('find_in_set', function ($id, $ids) use (&$matches) {
            $found = in_array((string) $id, explode(',', $ids ?? ''), true);
            $matches += (int) $found;
            return (int) $found;
        }, 2);

        $users = app(\App\Http\Controllers\UserController::class);
        $ids = '1,2,3,4,5,6,7';
        $users->editProfile(new \Illuminate\Http\Request(['user_id' => 1, 'interest_ids' => $ids]));
        $this->assertSame($ids, User::findOrFail(1)->interest_ids);
        $request = new \Illuminate\Http\Request(['my_user_id' => 1]);
        $this->assertSame(2, $users->fetchRandomProfile($request)->getData()->data->id);
        $this->assertGreaterThan(0, $matches);
        $matches = 0;
        $rooms = app(\App\Http\Controllers\RoomController::class)->fetchSuggestedRooms($request);
        $this->assertGreaterThan(0, $matches);
        $this->assertEqualsCanonicalizing([10, 11], array_column($rooms->getData(true)['data'], 'id'));
    }

    public function test_sensitive_mobile_routes_require_the_account_owner(): void
    {
        $this->postJson('/api/deleteUser', ['user_id' => 2])->assertUnauthorized();
        $token = $this->token(1);
        foreach ([
            ['/api/deleteUser', ['user_id' => 2]],
            ['/api/addPost', ['user_id' => 2]],
            ['/api/addReelComment', ['user_id' => 2, 'reel_id' => 1]],
            ['/api/deleteMyPost', ['user_id' => 2, 'post_id' => 1]],
            ['/api/posts/1/update', ['desc' => 'changed']],
            ['/api/Moderator/deletePostByModerator', ['user_id' => 1, 'post_id' => 1]],
        ] as [$endpoint, $body]) {
            $this->postJson($endpoint, $body, $this->headersFor($token))->assertForbidden();
        }
        $this->postJson('/api/verifyUser', ['user_id' => 1], $this->headersFor($token))->assertUnprocessable();
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('posts', 1);
    }

    public function test_chat_profile_uses_the_signed_in_account_as_viewer(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('interest_ids')->default('');
        });
        Schema::create('following_lists', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('my_user_id');
        });
        Schema::create('stories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
        });
        Schema::create('interests', function (Blueprint $table) {
            $table->id();
        });

        DB::table('following_lists')->insert(['user_id' => 2, 'my_user_id' => 1]);
        $headers = $this->headersFor($this->token(1));
        $this->postJson('/api/fetchProfile', ['my_user_id' => 2, 'user_id' => 1], $headers)
            ->assertOk()->assertJsonPath('data.id', 1)->assertJsonPath('data.followingStatus', 0);
        $this->postJson('/api/fetchProfile', ['my_user_id' => 2, 'user_id' => 2], $headers)
            ->assertOk()->assertJsonPath('data.id', 2)->assertJsonPath('data.followingStatus', 2);
    }

    public function test_admin_session_and_role_are_checked_before_mutation(): void
    {
        $this->postJson('/blockUserByAdmin/2')->assertRedirect();
        $this->assertDatabaseHas('users', ['id' => 2, 'is_block' => 0]);
        $this->withSession(['user_name' => 'viewer', 'user_type' => 0])
            ->postJson('/blockUserByAdmin/2')->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => 2, 'is_block' => 0]);
        $this->withSession(['user_name' => 'admin', 'user_type' => 1])
            ->postJson('/blockUserByAdmin/2')->assertOk();
        $this->assertDatabaseHas('users', ['id' => 2, 'is_block' => 1]);
    }

    public function test_admin_login_upgrades_legacy_passwords(): void
    {
        DB::table('admins')->insert([
            'user_name' => 'admin',
            'user_password' => 'test-only-password',
            'user_type' => 1,
        ]);
        $this->post('/login', ['user_name' => 'admin', 'user_password' => 'wrong'])
            ->assertSessionMissing('user_name');
        $this->post('/login', ['user_name' => 'admin', 'user_password' => 'test-only-password'])
            ->assertRedirect(route('index'))->assertSessionHas('user_name', 'admin');
        $stored = DB::table('admins')->value('user_password');
        $this->assertNotSame('test-only-password', $stored);
        $this->assertTrue(Hash::check('test-only-password', $stored));
    }

    public function test_presence_is_per_device_and_expires_without_a_heartbeat(): void
    {
        $this->freezeTime();
        $this->postJson('/api/chat-presence', ['online' => true])->assertUnauthorized();
        $a = $this->headersFor($this->token(1));
        $b = $this->headersFor($this->token(1));
        $viewer = $this->headersFor($this->token(2));
        $this->getJson('/api/chat-presence/1', $viewer)->assertOk()
            ->assertExactJson(['online' => false, 'last_seen_at' => null]);

        $this->postJson('/api/chat-presence', ['online' => true], $a)->assertNoContent();
        $this->postJson('/api/chat-presence', ['online' => true], $b)->assertNoContent();
        $this->postJson('/api/chat-presence', ['online' => false], $a)->assertNoContent();
        $this->getJson('/api/chat-presence/1', $viewer)->assertJsonPath('online', true);
        $lastSeen = now()->toIso8601String();
        $this->travel(66)->seconds();
        $this->getJson('/api/chat-presence/1', $viewer)->assertExactJson([
            'online' => false, 'last_seen_at' => $lastSeen,
        ]);

        DB::table('users')->where('id', 1)->update(['block_user_ids' => '2']);
        $this->getJson('/api/chat-presence/1', $viewer)->assertNotFound();
        $this->getJson('/api/chat-presence/2', $a)->assertNotFound();
        $this->travelBack();
    }

    private function token(int $id): string
    {
        return User::findOrFail($id)->createToken('test device', ['mobile'])->plainTextToken;
    }

    private function headersFor(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }
}
