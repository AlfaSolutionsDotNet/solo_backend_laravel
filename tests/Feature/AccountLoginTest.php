<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckHeader;
use Firebase\JWT\JWT;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AccountLoginTest extends TestCase
{
    private $signingKey;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
            'services.google_sign_in.client_ids' => ['google-test-app'],
            'services.apple_sign_in.client_id' => 'com.service.solo',
            'services.firebase_auth.project_id' => 'solo-test',
        ]);
        DB::purge('sqlite');
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('identity');
            $table->string('username');
            $table->string('full_name');
            $table->date('dob');
            $table->string('account_type');
            $table->integer('login_type');
            $table->boolean('is_block')->default(false);
            $table->integer('device_type');
            $table->string('device_token');
            $table->timestamps();
        });
        (require database_path('migrations/2026_12_04_000000_add_apple_email_hash_to_users.php'))->up();
        require_once database_path('migrations/2019_12_14_000001_create_personal_access_tokens_table.php');
        (new \CreatePersonalAccessTokensTable())->up();
        $this->withoutMiddleware(CheckHeader::class);

        $this->signingKey = openssl_pkey_new(['private_key_bits' => 2048]);
        $public = openssl_pkey_get_details($this->signingKey);
        $base64url = static fn ($value) => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $jwks = ['keys' => [[
            'kid' => 'test-key',
            'kty' => 'RSA',
            'alg' => 'RS256',
            'n' => $base64url($public['rsa']['n']),
            'e' => $base64url($public['rsa']['e']),
        ]]];
        Http::fake([
            'https://appleid.apple.com/auth/keys' => Http::response($jwks),
            'https://www.googleapis.com/oauth2/v3/certs' => Http::response($jwks),
            'https://www.googleapis.com/robot/v1/metadata/x509/*' => Http::response(['test-key' => $public['key']]),
        ]);
    }

    public function test_at_sign_is_never_accepted_as_part_of_a_username(): void
    {
        $email = 'signup@example.com';
        $pending = $this->emailToken($email, false);
        $verified = $this->emailToken($email);
        foreach (['@tester', 'te@ster', 'tester@', '@@', '@'] as $username) {
            $profile = ['username' => $username] + $this->profile();
            $this->postJson('/api/checkUsername', ['username' => $username])->assertJsonPath('status', false);
            $this->submit(2, $email, $pending, $profile)->assertStatus(422);
            $this->submit(2, $email, $verified, ['complete_email_profile' => true] + $profile)->assertStatus(422);
            $this->submit(1, 'apple-subject', $this->appleToken('apple-subject'), $profile)->assertStatus(422);
        }
        $this->assertDatabaseCount('users', 0);

        $key = 'pending-email-signup:'.hash('sha256', 'test-subject|'.$email);
        cache()->put($key, ['username' => '@tester'] + $this->profile(), now()->addDay());
        $this->submit(2, $email, $verified)->assertStatus(422)->assertJsonPath('code', 'profile_required');
        $this->assertDatabaseCount('users', 0);
        $this->submit(2, $email, $verified, ['complete_email_profile' => true] + $this->profile())
            ->assertOk()->assertJsonPath('data.username', 'tester');
        $this->postJson('/api/editProfile', ['user_id' => 1, 'username' => 'te@ster'])
            ->assertJsonPath('status', false);
        $this->withSession(['user_name' => 'admin', 'user_type' => 1])
            ->postJson('/editProfileFormWeb', ['user_id' => 1, 'username' => '@tester'])
            ->assertJsonPath('status', false);
        $this->assertDatabaseHas('users', ['identity' => $email, 'username' => 'tester']);
    }

    public function test_email_profile_is_created_only_after_verified_sign_in(): void
    {
        $email = 'person@example.com';
        $claims = [
            'iss' => 'https://securetoken.google.com/solo-test',
            'aud' => 'solo-test',
            'email' => $email,
            'firebase' => ['sign_in_provider' => 'password'],
            'auth_time' => time() - 10,
        ];
        $unverified = $this->token($claims + ['email_verified' => false]);
        $verified = $this->token($claims + ['email_verified' => true]);

        $this->submit(2, $email, $unverified)->assertForbidden();
        $this->submit(2, $email, $unverified, $this->profile())->assertOk()->assertExactJson(['status' => true]);
        $this->assertDatabaseCount('users', 0);
        $this->submit(2, strtoupper($email), $verified)->assertOk()
            ->assertJsonPath('data.identity', $email)
            ->assertJsonPath('data.username', 'tester')
            ->assertJsonPath('data.account_type', 'business');
        $this->submit(2, $email, $verified)->assertOk()->assertJsonPath('data.id', 1);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_existing_email_signup_cannot_change_or_return_the_existing_profile(): void
    {
        $email = 'original@example.com';
        $this->submit(2, $email, $this->emailToken($email, false), $this->profile())->assertOk();
        $verified = $this->emailToken($email);
        $this->submit(2, $email, $verified)->assertOk()->assertJsonPath('data.full_name', 'Test Person');

        $replacement = ['full_name' => 'Different Name', 'username' => 'replacement'] + $this->profile();
        $this->submit(2, strtoupper($email), $verified, $replacement)
            ->assertStatus(409)->assertJsonPath('code', 'email_already_registered')->assertJsonMissingPath('data');
        $this->submit(2, $email, $this->emailToken($email, false, 'other-subject'), $replacement)
            ->assertStatus(409)->assertJsonPath('code', 'email_already_registered');
        $this->submit(2, $email, $verified, ['complete_email_profile' => true] + $replacement)
            ->assertStatus(409)->assertJsonPath('code', 'email_already_registered');

        $this->submit(2, $email, $verified)->assertOk()
            ->assertJsonPath('data.full_name', 'Test Person')
            ->assertJsonPath('data.username', 'tester');
        $this->assertDatabaseCount('users', 1);
    }

    public function test_repeat_pending_signup_preserves_the_first_profile(): void
    {
        $email = 'pending@example.com';
        $unverified = $this->emailToken($email, false);
        $this->submit(2, $email, $unverified, $this->profile())->assertOk();
        $this->submit(2, $email, $unverified, ['full_name' => 'Replacement'] + $this->profile())
            ->assertStatus(409)->assertJsonPath('code', 'email_already_registered');
        $this->assertDatabaseCount('users', 0);
        $this->submit(2, $email, $this->emailToken($email))->assertOk()
            ->assertJsonPath('data.full_name', 'Test Person');
    }

    public function test_verified_sign_in_can_finish_an_interrupted_signup(): void
    {
        $email = 'incomplete@example.com';
        $verified = $this->emailToken($email);
        $finish = ['complete_email_profile' => true] + $this->profile();

        $this->submit(2, $email, $this->emailToken($email, false), $finish)->assertForbidden();
        $this->submit(2, $email, $verified, $this->profile())->assertStatus(409);
        $this->submit(2, $email, $verified)->assertStatus(422)->assertJsonPath('code', 'profile_required');
        $this->submit(2, $email, $verified, $finish)->assertOk()->assertJsonPath('data.id', 1);
        $this->submit(2, $email, $verified)->assertOk()->assertJsonPath('data.id', 1);
    }

    public function test_pending_username_conflict_allows_profile_completion_with_another_name(): void
    {
        $email = 'pending@example.com';
        $this->submit(2, $email, $this->emailToken($email, false), $this->profile())->assertOk();
        $otherEmail = 'other@example.com';
        $this->submit(2, $otherEmail, $this->emailToken($otherEmail),
            ['complete_email_profile' => true] + $this->profile())->assertOk();

        $verified = $this->emailToken($email);
        $this->submit(2, $email, $verified)->assertStatus(409)->assertJsonPath('code', 'profile_required');
        $this->submit(2, $email, $verified,
            ['complete_email_profile' => true, 'username' => 'available'] + $this->profile())
            ->assertOk()->assertJsonPath('data.username', 'available');
    }

    public function test_admin_can_search_by_email_and_cannot_set_an_existing_username(): void
    {
        $this->withSession(['user_name' => 'test-admin', 'user_type' => 1]);
        $email = 'admin-search@example.com';
        $this->submit(2, $email, $this->emailToken($email),
            ['complete_email_profile' => true, 'full_name' => '<b>Test</b>'] + $this->profile())->assertOk();
        $response = $this->postJson('/userListWeb', ['search' => ['value' => strtoupper($email)]]);
        $response->assertOk()->assertJsonPath('recordsFiltered', 1)
            ->assertJsonPath('data.0.1', '&lt;b&gt;Test&lt;/b&gt;')
            ->assertJsonPath('data.0.3', 'Email and password<br><small>'.$email.'</small>');

        $otherEmail = 'other@example.com';
        $this->submit(2, $otherEmail, $this->emailToken($otherEmail),
            ['complete_email_profile' => true, 'username' => 'other'] + $this->profile())->assertOk();
        $this->postJson('/editProfileFormWeb', ['user_id' => 2, 'username' => 'tester'])
            ->assertOk()->assertJsonPath('status', false);
        $this->withSession(['user_type' => 0])
            ->postJson('/editProfileFormWeb', ['user_id' => 2, 'username' => 'new-name'])
            ->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => 2, 'username' => 'other']);
    }

    public function test_blocked_email_account_cannot_sign_in(): void
    {
        $email = 'blocked@example.com';
        $verified = $this->emailToken($email);
        $this->submit(2, $email, $verified, ['complete_email_profile' => true] + $this->profile())->assertOk();
        DB::table('users')->where('id', 1)->update(['is_block' => true]);

        $this->submit(2, $email, $verified)->assertForbidden()
            ->assertJsonPath('code', 'account_blocked')->assertJsonMissingPath('data');
    }

    private function emailToken(string $email, bool $verified = true, string $subject = 'test-subject'): string
    {
        return $this->token([
            'iss' => 'https://securetoken.google.com/solo-test',
            'aud' => 'solo-test',
            'email' => $email,
            'sub' => $subject,
            'email_verified' => $verified,
            'firebase' => ['sign_in_provider' => 'password'],
            'auth_time' => time() - 10,
        ]);
    }

    public function test_social_lookup_and_signup_support_apple_subjects_and_google_emails(): void
    {
        $apple = $this->token(['iss' => 'https://appleid.apple.com', 'aud' => 'com.service.solo']);
        $google = $this->token([
            'iss' => 'https://accounts.google.com',
            'aud' => 'google-test-app',
            'email' => 'google@example.com',
            'email_verified' => true,
        ]);

        $this->submit(1, 'test-subject', $apple, ['lookup_only' => true])
            ->assertOk()->assertJsonPath('data', null);
        $this->submit(1, 'test-subject', $apple, $this->profile())->assertOk()
            ->assertJsonPath('data.login_type', 1);
        $this->submit(1, 'test-subject', $apple, ['lookup_only' => true])
            ->assertOk()->assertJsonPath('data.id', 1);
        $this->submit(0, 'google@example.com', $google, $this->profile())->assertStatus(409);
        $this->submit(0, 'google@example.com', $google, ['username' => 'googleuser'] + $this->profile())
            ->assertOk()->assertJsonPath('data.username', 'googleuser');
        $this->submit(0, 'google@example.com', $google, ['lookup_only' => true])
            ->assertOk()->assertJsonPath('data.id', 2);
        $this->assertDatabaseCount('users', 2);
    }

    public function test_apple_signup_with_existing_subject_returns_conflict_and_regular_sign_in_preserves_profile(): void
    {
        $apple = $this->appleToken('apple-subject');
        $this->submit(1, 'apple-subject', $apple, $this->profile())->assertOk();
        $this->submit(1, 'apple-subject', $apple, ['full_name' => 'Different Name'] + $this->profile())
            ->assertStatus(409)->assertJsonPath('code', 'apple_already_registered')->assertJsonMissingPath('data');

        $this->submit(1, 'apple-subject', $apple, ['lookup_only' => true])->assertOk()
            ->assertJsonPath('data.full_name', 'Test Person')->assertJsonPath('data.id', 1);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_apple_uses_verified_email_only_as_a_duplicate_check(): void
    {
        $email = 'person@example.com';
        $this->submit(2, $email, $this->emailToken($email),
            ['complete_email_profile' => true] + $this->profile())->assertOk();
        $apple = $this->appleToken('apple-subject', strtoupper($email), 'true');
        $this->submit(1, 'apple-subject', $apple, ['lookup_only' => true])
            ->assertStatus(409)->assertJsonPath('code', 'sign_in_method_mismatch');
        $this->submit(1, 'apple-subject', $apple, ['username' => 'other'] + $this->profile())
            ->assertStatus(409)->assertJsonMissingPath('data');

        $unverified = $this->appleToken('apple-subject', $email, false);
        $this->submit(1, 'apple-subject', $unverified, ['lookup_only' => true])
            ->assertOk()->assertJsonPath('data', null);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_apple_relay_address_preserves_subject_sign_in_and_blocks_only_exact_matches(): void
    {
        $relay = 'relay@privaterelay.appleid.com';
        $apple = $this->appleToken('apple-subject', $relay);
        $this->submit(1, 'apple-subject', $apple, $this->profile())->assertOk()
            ->assertJsonMissingPath('data.apple_email_hash');
        $this->submit(1, 'apple-subject', $this->appleToken('apple-subject'), ['lookup_only' => true])
            ->assertOk()->assertJsonPath('data.id', 1);
        $this->submit(1, 'other-subject', $this->appleToken('other-subject', $relay), ['lookup_only' => true])
            ->assertStatus(409)->assertJsonMissingPath('data');
        $this->submit(2, $relay, $this->emailToken($relay))->assertStatus(409)
            ->assertJsonPath('code', 'sign_in_method_mismatch');
        $email = 'person@example.com';
        $this->submit(2, $email, $this->emailToken($email),
            ['complete_email_profile' => true, 'username' => 'other'] + $this->profile())->assertOk();

        DB::table('users')->where('id', 1)->update(['is_block' => true]);
        $this->submit(1, 'apple-subject', $apple, ['lookup_only' => true])
            ->assertForbidden()->assertJsonPath('code', 'account_blocked');
        $this->assertDatabaseCount('users', 2);
    }

    public function test_missing_apple_email_hash_migration_does_not_break_sign_in(): void
    {
        $migration = require database_path('migrations/2026_12_04_000000_add_apple_email_hash_to_users.php');
        $migration->down();

        $email = 'existing@example.com';
        $apple = $this->appleToken('apple-subject', $email);
        $this->submit(1, 'apple-subject', $apple, $this->profile())->assertOk()
            ->assertJsonPath('data.id', 1);
        $this->submit(1, 'apple-subject', $apple, ['lookup_only' => true])->assertOk()
            ->assertJsonPath('data.id', 1);

        $otherEmail = 'email-account@example.com';
        $this->submit(2, $otherEmail, $this->emailToken($otherEmail),
            ['complete_email_profile' => true, 'username' => 'other'] + $this->profile())->assertOk();
        $this->submit(1, 'other-apple-subject', $this->appleToken('other-apple-subject', $otherEmail),
            ['lookup_only' => true])->assertStatus(409)
            ->assertJsonPath('code', 'sign_in_method_mismatch');

        $migration->up();
        $this->submit(1, 'apple-subject', $apple, ['lookup_only' => true])->assertOk();
        $this->assertDatabaseHas('users', ['id' => 1, 'apple_email_hash' => hash('sha256', $email)]);
    }

    private function appleToken(string $subject, ?string $email = null, $verified = true): string
    {
        return $this->token([
            'iss' => 'https://appleid.apple.com',
            'aud' => 'com.service.solo',
            'sub' => $subject,
            'email' => $email,
            'email_verified' => $verified,
        ]);
    }

    public function test_invalid_audience_missing_token_and_mismatched_identity_are_rejected(): void
    {
        $claims = ['iss' => 'https://appleid.apple.com', 'aud' => 'com.service.solo'];
        $this->submit(1, 'test-subject', '')->assertUnauthorized();
        $this->submit(1, 'test-subject', $this->token(['aud' => 'other-app'] + $claims))->assertUnauthorized();
        $this->submit(1, 'different-subject', $this->token($claims))->assertUnauthorized();
        $this->assertDatabaseCount('users', 0);
    }

    private function token(array $claims): string
    {
        return JWT::encode($claims + [
            'sub' => 'test-subject',
            'iat' => time() - 10,
            'exp' => time() + 600,
        ], $this->signingKey, 'RS256', 'test-key');
    }

    private function submit(int $type, string $identity, string $token, array $fields = [])
    {
        return $this->postJson('/api/addUser', $fields + [
            'identity' => $identity,
            'login_type' => $type,
            'device_type' => 1,
            'device_token' => 'unavailable',
            'provider_token' => $token,
        ]);
    }

    private function profile(): array
    {
        return ['full_name' => 'Test Person', 'dob' => '1999-01-01', 'account_type' => 'business', 'username' => 'tester'];
    }
}
