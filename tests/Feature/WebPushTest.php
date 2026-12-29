<?php

namespace Tests\Feature;

use App\Jobs\SendWebPushJob;
use App\Models\User;
use App\Models\WebPushToken;
use App\Services\FirebaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * Browser push: the dashboard saves a browser's Firebase token, and every
 * bell on the `push` channel is sent to it through FCM HTTP v1. Google is
 * faked: its OAuth endpoint and FCM's send endpoint.
 */
class WebPushTest extends TestCase
{
    use FakesAuthServer, RefreshDatabase;

    private const TOKEN_A = 'browser-token-aaaaaaaaaaaaaaaaaaaa';
    private const TOKEN_B = 'browser-token-bbbbbbbbbbbbbbbbbbbb';

    private string $publicKey;

    /** @var array<int, Request> what was sent to FCM */
    private array $sent = [];

    private int $oauthCalls = 0;

    private ?Request $lastOauthRequest = null;

    /** token => [status, error] FCM answers for it; default 200 */
    private array $fcmAnswers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeAuthServer(); // user 9, Dana
        User::create(['id' => 10, 'name' => 'Ahmad', 'email' => 'ahmad@example.com']);
        Cache::flush();

        Http::fake([
            'oauth2.googleapis.com/*' => function (Request $request) {
                $this->oauthCalls++;
                $this->lastOauthRequest = $request;

                return Http::response(['access_token' => 'google-access-token', 'expires_in' => 3600, 'token_type' => 'Bearer']);
            },
            'fcm.googleapis.com/*' => function (Request $request) {
                $this->sent[] = $request;
                [$status, $error] = $this->fcmAnswers[$request['message']['token']] ?? [200, null];

                return $status === 200
                    ? Http::response(['name' => 'projects/demo/messages/1'])
                    : Http::response(['error' => $error], $status);
            },
        ]);
    }

    /** A real service-account-shaped key, so the JWT signature can be checked. */
    private function configureFirebase(): void
    {
        $config = tempnam(sys_get_temp_dir(), 'ossl'); // Windows PHP ships no openssl.cnf
        file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n");
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $config]);
        openssl_pkey_export($key, $privatePem, null, ['config' => $config]);
        $this->publicKey = openssl_pkey_get_details($key)['key'];
        @unlink($config);

        config([
            'services.firebase.credentials' => json_encode([
                'type' => 'service_account',
                'project_id' => 'demo-project',
                'client_email' => 'push@demo-project.iam.gserviceaccount.com',
                'private_key' => $privatePem,
                'token_uri' => 'https://oauth2.googleapis.com/token',
            ]),
            'services.firebase.project_id' => null,
            'services.firebase.web_push_click_base' => 'https://dashboard.test',
        ]);
        app()->forgetInstance(FirebaseService::class);
    }

    private function tokenFor(int $userId, string $token): void
    {
        WebPushToken::create(['user_id' => $userId, 'token' => $token]);
    }

    // ── Saving the browser's token ────────────────────────────────────────

    public function test_the_dashboard_saves_and_removes_this_browsers_token(): void
    {
        $this->postJson('/api/notifications/push-tokens', ['token' => self::TOKEN_A], $this->headers() + ['User-Agent' => 'Chrome on Windows'])
            ->assertOk();

        $row = WebPushToken::sole();
        $this->assertSame(9, (int) $row->user_id);
        $this->assertSame('Chrome on Windows', $row->user_agent);

        $this->postJson('/api/notifications/push-tokens', ['token' => self::TOKEN_A], $this->headers())->assertOk();
        $this->assertSame(1, WebPushToken::count(), 'saving again does not duplicate');

        $this->deleteJson('/api/notifications/push-tokens', ['token' => self::TOKEN_A], $this->headers())->assertOk();
        $this->assertSame(0, WebPushToken::count());
    }

    public function test_a_shared_browser_moves_to_whoever_signs_in(): void
    {
        $this->tokenFor(10, self::TOKEN_A);

        $this->postJson('/api/notifications/push-tokens', ['token' => self::TOKEN_A], $this->headers())->assertOk();

        $this->assertSame(9, (int) WebPushToken::sole()->user_id);
    }

    public function test_you_cannot_remove_someone_elses_token(): void
    {
        $this->tokenFor(10, self::TOKEN_A);

        $this->deleteJson('/api/notifications/push-tokens', ['token' => self::TOKEN_A], $this->headers())->assertOk();

        $this->assertSame(1, WebPushToken::count());
    }

    public function test_a_bad_token_is_refused(): void
    {
        $this->postJson('/api/notifications/push-tokens', [], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->postJson('/api/notifications/push-tokens', ['token' => 'short'], $this->headers())->assertUnprocessable();
        $this->postJson('/api/notifications/push-tokens', ['token' => str_repeat('a', 30).' x'], $this->headers())->assertUnprocessable();
    }

    // ── Sending ───────────────────────────────────────────────────────────

    public function test_a_new_announcement_is_pushed_to_every_browser_of_every_user(): void
    {
        $this->configureFirebase();
        $this->tokenFor(9, self::TOKEN_A);
        $this->tokenFor(10, self::TOKEN_B);

        $id = $this->postJson('/api/announcements', ['title' => 'Hello', 'body' => 'World'], $this->headers())
            ->assertCreated()
            ->json('id');

        $this->assertCount(2, $this->sent);
        $this->assertEqualsCanonicalizing([self::TOKEN_A, self::TOKEN_B], array_map(fn ($r) => $r['message']['token'], $this->sent));

        $request = $this->sent[0];
        $this->assertSame('https://fcm.googleapis.com/v1/projects/demo-project/messages:send', $request->url());
        $this->assertTrue($request->hasHeader('Authorization', 'Bearer google-access-token'));

        $message = $request['message'];
        $this->assertSame('Hello', $message['notification']['title']);
        $this->assertSame('World', $message['notification']['body']);
        $this->assertSame('announcement.created', $message['data']['type']);
        $this->assertSame((string) $id, $message['data']['announcement_id'], 'FCM data values are strings');
        $this->assertSame("announcement-{$id}", $message['webpush']['notification']['tag']);
        $this->assertSame(
            'https://dashboard.test/push?'.http_build_query(['type' => 'announcement.created', 'announcement_id' => $id, 'action_url' => "/announcements/{$id}"]),
            $message['webpush']['fcm_options']['link'],
        );
    }

    public function test_comment_bells_are_pushed_too(): void
    {
        $this->configureFirebase();
        $this->tokenFor(10, self::TOKEN_B);
        $post = \App\Models\Announcement::create(['title' => 'A', 'body' => 'B', 'created_by' => 10]);

        $this->postJson("/api/announcements/{$post->id}/comments", ['body' => 'Nice'], $this->headers())->assertCreated();

        $this->assertCount(1, $this->sent);
        $this->assertSame('announcement.comment.new', $this->sent[0]['message']['data']['type']);
        $this->assertSame('Dana commented on your announcement', $this->sent[0]['message']['notification']['title']);
    }

    public function test_the_oauth_token_is_signed_with_the_service_account_key_and_cached(): void
    {
        $this->configureFirebase();
        $this->tokenFor(9, self::TOKEN_A);

        (new SendWebPushJob(9, ['type' => 'x', 'title' => 'One']))->handle(app(FirebaseService::class));
        (new SendWebPushJob(9, ['type' => 'x', 'title' => 'Two']))->handle(app(FirebaseService::class));

        $this->assertCount(2, $this->sent);
        $this->assertSame(1, $this->oauthCalls, 'asked Google for a token once, then reused it');
        $oauthRequest = $this->lastOauthRequest;
        $this->assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $oauthRequest['grant_type']);

        [$header, $claims, $signature] = explode('.', $oauthRequest['assertion']);
        $decode = fn (string $s) => base64_decode(strtr($s, '-_', '+/'));
        $this->assertSame(1, openssl_verify("{$header}.{$claims}", $decode($signature), $this->publicKey, OPENSSL_ALGO_SHA256), 'RS256 signature checks out');

        $claims = json_decode($decode($claims), true);
        $this->assertSame('push@demo-project.iam.gserviceaccount.com', $claims['iss']);
        $this->assertSame('https://www.googleapis.com/auth/firebase.messaging', $claims['scope']);
        $this->assertSame('https://oauth2.googleapis.com/token', $claims['aud']);
        $this->assertSame(3600, $claims['exp'] - $claims['iat']);
    }

    public function test_a_browser_that_unsubscribed_is_forgotten_and_others_still_get_it(): void
    {
        $this->configureFirebase();
        $this->tokenFor(9, self::TOKEN_A);
        $this->tokenFor(9, self::TOKEN_B);
        $this->fcmAnswers[self::TOKEN_A] = [404, ['code' => 404, 'status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]];

        (new SendWebPushJob(9, ['type' => 'x', 'title' => 'Hi']))->handle(app(FirebaseService::class));

        $this->assertSame([self::TOKEN_B], WebPushToken::pluck('token')->all());
    }

    public function test_any_other_firebase_error_fails_the_job_so_it_retries_and_keeps_the_token(): void
    {
        $this->configureFirebase();
        $this->tokenFor(9, self::TOKEN_A);
        $this->fcmAnswers[self::TOKEN_A] = [503, ['code' => 503, 'status' => 'UNAVAILABLE', 'message' => 'try later']];

        try {
            (new SendWebPushJob(9, ['type' => 'x', 'title' => 'Hi']))->handle(app(FirebaseService::class));
            $this->fail('expected an exception');
        } catch (RequestException) {
        }

        $this->assertSame(1, WebPushToken::count());
    }

    public function test_without_firebase_keys_nothing_is_sent_and_the_bell_still_works(): void
    {
        config(['services.firebase.credentials' => null]);
        $this->tokenFor(10, self::TOKEN_B);

        $this->postJson('/api/announcements', ['title' => 'Hello', 'body' => 'World'], $this->headers())->assertCreated();

        $this->assertSame([], $this->sent);
        $this->assertSame(0, $this->oauthCalls);
        $this->assertSame(1, \App\Models\InAppNotification::where('user_id', 10)->count());
    }

    public function test_the_html_of_a_post_becomes_plain_text(): void
    {
        $this->configureFirebase();
        $this->tokenFor(10, self::TOKEN_B);

        $this->postJson('/api/announcements', ['title' => 'Hello', 'body' => '<p>Hi&nbsp;<b>all</b> &amp; welcome</p><p>Line two</p>'], $this->headers())
            ->assertCreated();

        $this->assertSame('Hi all & welcome Line two', $this->sent[0]['message']['notification']['body']);
        $this->assertSame('Hi all & welcome Line two', $this->sent[0]['message']['webpush']['notification']['body']);
    }

    public function test_a_local_http_dashboard_gets_no_click_link(): void
    {
        $this->configureFirebase();
        config(['services.firebase.web_push_click_base' => 'http://localhost:3000']);
        $this->tokenFor(9, self::TOKEN_A);

        (new SendWebPushJob(9, ['type' => 'x', 'title' => 'Hi']))->handle(app(FirebaseService::class));

        $this->assertCount(1, $this->sent);
        $this->assertArrayNotHasKey('fcm_options', $this->sent[0]['message']['webpush']);
    }

    public function test_a_broken_key_turns_push_off_instead_of_failing(): void
    {
        config(['services.firebase.credentials' => '{"not":"a key"}']);
        $this->tokenFor(9, self::TOKEN_A);

        (new SendWebPushJob(9, ['type' => 'x', 'title' => 'Hi']))->handle(app(FirebaseService::class));

        $this->assertSame([], $this->sent);
    }
}
