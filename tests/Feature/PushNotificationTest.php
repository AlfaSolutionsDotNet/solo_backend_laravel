<?php

namespace Tests\Feature;

use App\Models\SavedNotification;
use App\Models\User;
use App\Services\FcmSender;
use App\Services\PushNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PushNotificationTest extends TestCase
{
    private array $sessions = [];
    private FcmSender $sender;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'push.webhook_secret' => 'webhook', 'push.group_seconds' => 300,
            'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        DB::purge('sqlite');
        DB::statement('CREATE TABLE users(id INTEGER PRIMARY KEY, full_name TEXT, is_block INTEGER DEFAULT 0,
            block_user_ids TEXT, is_push_notifications INTEGER DEFAULT 1, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE saved_notifications(id INTEGER PRIMARY KEY, my_user_id INTEGER,
            user_id INTEGER, type INTEGER, post_id INTEGER, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE posts(id INTEGER, user_id INTEGER)');
        DB::statement('CREATE TABLE rooms(id INTEGER, title TEXT)');
        DB::statement('CREATE TABLE room_users(room_id INTEGER, user_id INTEGER, type INTEGER, is_mute INTEGER)');
        require_once database_path('migrations/2019_12_14_000001_create_personal_access_tokens_table.php');
        (new \CreatePersonalAccessTokensTable())->up();
        (require database_path('migrations/2026_12_18_000000_create_push_delivery_tables.php'))->up();
        foreach ([1,2,3,4] as $id) {
            DB::table('users')->insert(['id'=>$id, 'full_name'=>"User$id"]);
            $session = User::find($id)->createToken('test',['mobile']);
            $this->sessions[$id] = $session;
            PushNotifications::register($id,$session->accessToken->id,"device$id");
        }
        $this->sender = new class extends FcmSender {
            public array $sent = [];
            public function send(string $token,string $title,string $body,array $data): bool
            {
                $this->sent[] = self::message($token,$title,$body,$data);
                return true;
            }
        };
        $this->app->instance(FcmSender::class,$this->sender);
    }

    private function drain(): array
    {
        while ($job = Queue::connection('push')->pop('chats') ?? Queue::connection('push')->pop('push')) {
            $job->fire();
        }
        return $this->sender->sent;
    }

    public function test_signed_chat_is_immediate_deduplicated_and_authenticated(): void
    {
        $session = $this->sessions[2]->accessToken;
        $event = ['session'=>$session->id,'sender'=>2,'conversation'=>'1-2',
            'id'=>'123','type'=>'TEXT','text'=>' hi 🌍 ',
            'proof'=>hash_hmac('sha256','chat-v1|1-2|123|2|TEXT| hi 🌍 ', $session->token)];
        $post = function ($data, $secret='webhook') {
            $stamp = (string) time();
            $json = json_encode($data);
            return $this->call('POST','/api/push/chat',[],[],[],[
                'CONTENT_TYPE'=>'application/json','HTTP_ACCEPT'=>'application/json',
                'HTTP_X_SOLO_TIME'=>$stamp,'HTTP_X_SOLO_SIGNATURE'=>hash_hmac('sha256',$stamp.'.'.$json,$secret)
            ],$json);
        };
        $post($event,'bad')->assertForbidden();
        $post(array_merge($event,['text'=>'changed']))->assertNoContent()->assertHeader('X-Solo-Chat', 'sender-rejected');
        $this->assertDatabaseCount('push_jobs',0);
        $post($event)->assertNoContent();
        $post($event)->assertNoContent();
        $this->assertDatabaseCount('push_jobs',1);
        $this->assertStringNotContainsString(' hi ',DB::table('push_jobs')->value('payload'));
        $sent = $this->drain();
        $this->assertCount(1,$sent);
        $this->assertSame('device1',$sent[0]['token']);
        $this->assertSame('hi 🌍',$sent[0]['notification']['body']);
        $this->assertSame('2',$sent[0]['data']['target_id']);
        $this->assertSame('high',$sent[0]['android']['priority']);
        $this->assertSame('10',$sent[0]['apns']['headers']['apns-priority']);
    }

    public function test_room_membership_mute_and_revoked_devices(): void
    {
        DB::statement("INSERT INTO rooms VALUES (7,'Music')");
        DB::statement('INSERT INTO room_users VALUES (7,1,2,0),(7,2,3,0),(7,3,5,1),(7,4,2,0)');
        PushNotifications::chat('room_7','100',1,'Hi');
        $this->assertDatabaseCount('push_jobs',2);
        $this->sessions[4]->accessToken->delete();
        $sent = $this->drain();
        $this->assertCount(1,$sent);
        $this->assertSame('device2',$sent[0]['token']);
        $this->assertSame('room_chat',$sent[0]['data']['kind']);
        $this->assertSame('Music',$sent[0]['notification']['title']);
    }

    public function test_group_windows_distinct_people_and_immediate_follow(): void
    {
        DB::statement('INSERT INTO posts VALUES (8,1)');
        $save = fn ($type,$user) => (new SavedNotification())->forceFill([
            'type'=>$type,'post_id'=>8,'user_id'=>$user,'my_user_id'=>1])->save();
        $save(3,2);
        $save(3,3);
        $save(2,2);
        $save(2,2);
        $save(1,4);
        $this->assertDatabaseCount('push_jobs',3);
        $this->assertSame('profile',$this->drain()[0]['data']['kind']);
        $this->travel(301)->seconds();
        $sent = $this->drain();
        $this->assertCount(3,$sent);
        $this->assertSame('2 people liked your post.',$sent[1]['notification']['body']);
        $this->assertSame('User2 commented on your post.',$sent[2]['notification']['body']);
        $save(3,4);
        $this->assertDatabaseCount('push_jobs',1);
    }

    public function test_fcm_retries_busy_provider_and_removes_unregistered_tokens(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'push-test');
        try {
            file_put_contents($path, '{"project_id":"example"}');
            config(['push.credentials' => $path]);
            \Illuminate\Support\Facades\Cache::put('fcm.access.example', 'fake', 60);
            \Illuminate\Support\Facades\Http::fakeSequence()
                ->push([], 503)
                ->push(['error' => ['details' => [['errorCode' => 'UNREGISTERED']]]], 404);
            $this->app->instance(FcmSender::class, new FcmSender());
            PushNotifications::chat('1-2','100',2,'Hi');
            $job = Queue::connection('push')->pop('chats');
            try {
                $job->fire();
                $this->fail('Transient error must bubble to the worker');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('503', $e->getMessage());
                $job->release(5);
            }
            $this->assertDatabaseCount('push_devices',4);
            $this->travel(6)->seconds();
            $this->drain();
            $this->assertDatabaseMissing('push_devices',['user_id'=>1]);
            $this->assertDatabaseCount('push_jobs',0);
        } finally {
            unlink($path);
        }
    }

    public function test_fcm_distinguishes_invalid_payload_from_invalid_token(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'push-test');
        try {
            file_put_contents($path, '{"project_id":"example"}');
            config(['push.credentials' => $path]);
            \Illuminate\Support\Facades\Cache::put('fcm.access.example', 'fake', 60);
            $code = ['errorCode' => 'INVALID_ARGUMENT'];
            \Illuminate\Support\Facades\Http::fakeSequence()
                ->push(['error' => ['message' => 'secret', 'details' => [$code,
                    ['fieldViolations' => [['field' => 'message.data[0].value', 'description' => 'secret']]],
                ]]], 400)
                ->push(['error' => ['message' => 'The registration token is not a valid FCM registration token',
                    'details' => [$code]]], 400);
            $sender = new FcmSender();
            $data = ['event_id' => 'test', 'kind' => 'notifications'];
            try {
                $sender->send('secret', 'title', 'body', $data);
                $this->fail('Payload errors must preserve the device');
            } catch (\RuntimeException $error) {
                $this->assertSame('FCM rejected delivery (HTTP 400, INVALID_ARGUMENT, field=message.data[0].value)', $error->getMessage());
            }
            $this->assertFalse($sender->send('secret', 'title', 'body', $data));
        } finally {
            unlink($path);
        }
    }

    public function test_multiple_devices_and_account_switch(): void
    {
        $second = User::find(1)->createToken('second', ['mobile']);
        PushNotifications::register(1, $second->accessToken->id, 'second');
        PushNotifications::chat('1-2','100',2,'Hi');
        $this->assertDatabaseCount('push_jobs',2);
        PushNotifications::register(4, $this->sessions[4]->accessToken->id, 'second');
        $sent = $this->drain();
        $this->assertCount(1, $sent);
        $this->assertSame('device1', $sent[0]['token']);
    }

    public function test_block_and_opt_out_are_checked_at_send_time(): void
    {
        PushNotifications::chat('1-2','100',2,'Private');
        PushNotifications::chat('2-3','101',2,'Private');
        DB::table('users')->where('id',1)->update(['block_user_ids'=>'2']);
        DB::table('users')->where('id',3)->update(['is_push_notifications'=>0]);
        $this->assertSame([],$this->drain());
    }

    public function test_pull_deduplicates_delayed_messages_and_leaves_failed_imports_unacknowledged(): void
    {
        \Illuminate\Support\Facades\Cache::put('pubsub.access.solo-e8462', 'test', 60);
        $session = $this->sessions[2]->accessToken;
        $body = json_encode(['session'=>$session->id,'sender'=>2,'conversation'=>'1-2',
            'id'=>'123','type'=>'TEXT','text'=>'hello',
            'proof'=>hash_hmac('sha256','chat-v1|1-2|123|2|TEXT|hello', $session->token)]);
        $stamp = (string) (time() - 600);
        $message = ['data'=>base64_encode($body), 'attributes'=>['stamp'=>$stamp,
            'signature'=>hash_hmac('sha256',$stamp.'.'.$body,'webhook')]];
        $bad = $message;
        $bad['attributes']['signature'] = 'wrong';
        \Illuminate\Support\Facades\Http::fake([
            '*:pull'=>\Illuminate\Support\Facades\Http::response(['receivedMessages'=>[
                ['ackId'=>'bad','message'=>$bad], ['ackId'=>'one','message'=>$message],
                ['ackId'=>'two','message'=>$message],
            ]]),
            '*:acknowledge'=>\Illuminate\Support\Facades\Http::response([]),
        ]);
        $this->artisan('chat:pull')->assertExitCode(1);
        \Illuminate\Support\Facades\Http::assertSent(fn ($request) =>
            str_ends_with($request->url(), ':acknowledge') && $request['ackIds'] === ['one','two']);
        $this->assertCount(1, $this->drain());
    }
}
