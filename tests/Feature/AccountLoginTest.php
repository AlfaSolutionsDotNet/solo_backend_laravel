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
            $table->integer('device_type');
            $table->string('device_token');
            $table->timestamps();
        });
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
