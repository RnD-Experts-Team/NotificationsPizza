<?php

namespace App\Services;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Sends push messages with Firebase Cloud Messaging HTTP v1.
 *
 * Google shut down the old API (fcm/send + a "server key") in 2024. v1 needs
 * a short-lived OAuth token, made here from the project's service-account key
 * (FIREBASE_CREDENTIALS: the JSON file's path, or the JSON itself): a JWT
 * signed with the key's private key, swapped at Google for an access token,
 * cached until shortly before it expires. No extra package — openssl does it.
 *
 * Not configured → isConfigured() is false and callers send nothing; the
 * in-app bell still works.
 */
class FirebaseService
{
    public const SENT = 'sent';

    /** The token is dead (browser/app unsubscribed or reinstalled): delete it. */
    public const INVALID_TOKEN = 'invalid_token';

    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private const ACCESS_TOKEN_CACHE_KEY = 'firebase:access_token';

    private ?array $credentials = null;

    public function isConfigured(): bool
    {
        return $this->credentials() !== null && $this->projectId() !== null;
    }

    /**
     * One message to one token. `$payload` is the notification payload every
     * channel gets (type, title, body, action_url, ids...). `$link`: where a
     * click on a browser notification goes (absolute https URL), or null.
     *
     * @return self::SENT|self::INVALID_TOKEN
     * @throws RequestException on any other error (the job retries)
     */
    public function send(string $token, array $payload, ?string $link = null): string
    {
        // A system notification shows plain text: the post's body is HTML.
        $title = $this->plainText(data_get($payload, 'title'), 120);
        $body = $this->plainText(data_get($payload, 'body'), 200);

        $webpush = [
            'notification' => array_filter([
                'title' => $title,
                'body' => $body,
                'icon' => config('services.firebase.web_push_icon'),
                // Same tag = a newer one replaces the older on screen (e.g. many comments).
                'tag' => isset($payload['announcement_id']) ? 'announcement-'.$payload['announcement_id'] : null,
            ], fn ($v) => $v !== null && $v !== ''),
        ];

        if ($link !== null) {
            $webpush['fcm_options'] = ['link' => $link];
        }

        $response = Http::withToken($this->accessToken())
            ->acceptJson()
            ->post("https://fcm.googleapis.com/v1/projects/{$this->projectId()}/messages:send", [
                'message' => [
                    'token' => $token,
                    'notification' => [
                        'title' => $title,
                        'body' => $body,
                    ],
                    'data' => $this->stringMap($payload),
                    'webpush' => $webpush,
                ],
            ]);

        if ($response->successful()) {
            return self::SENT;
        }

        if ($this->isDeadToken($response->status(), (array) $response->json('error', []))) {
            return self::INVALID_TOKEN;
        }

        if ($response->status() === 401) {
            Cache::forget(self::ACCESS_TOKEN_CACHE_KEY); // the next try gets a fresh one
        }

        $response->throw();

        return self::SENT; // not reached
    }

    /** Google's OAuth token for FCM, cached until 5 minutes before it expires. */
    private function accessToken(): string
    {
        $cached = Cache::get(self::ACCESS_TOKEN_CACHE_KEY);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $credentials = $this->credentials() ?? throw new RuntimeException('Firebase is not configured (FIREBASE_CREDENTIALS).');
        $tokenUri = $credentials['token_uri'] ?? 'https://oauth2.googleapis.com/token';

        $response = Http::asForm()->acceptJson()->post($tokenUri, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $this->signedJwt($credentials, $tokenUri),
        ])->throw();

        $token = (string) $response->json('access_token');
        $ttl = max(60, (int) $response->json('expires_in', 3600) - 300);

        Cache::put(self::ACCESS_TOKEN_CACHE_KEY, $token, $ttl);

        return $token;
    }

    private function signedJwt(array $credentials, string $audience): string
    {
        $now = time();
        $segments = [
            $this->base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
            $this->base64Url(json_encode([
                'iss' => $credentials['client_email'],
                'scope' => self::SCOPE,
                'aud' => $audience,
                'iat' => $now,
                'exp' => $now + 3600,
            ])),
        ];

        $key = openssl_pkey_get_private($credentials['private_key']);

        if ($key === false || !openssl_sign(implode('.', $segments), $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Firebase: the service-account private_key could not sign the token.');
        }

        $segments[] = $this->base64Url($signature);

        return implode('.', $segments);
    }

    /**
     * The service-account JSON (from a path, or inline), or null when unset
     * or unusable. A broken value is logged once per process, not per message.
     */
    private function credentials(): ?array
    {
        if ($this->credentials !== null) {
            return $this->credentials;
        }

        $value = trim((string) config('services.firebase.credentials'));

        if ($value === '') {
            return null;
        }

        $json = str_starts_with($value, '{') ? $value : (is_readable($value) ? (string) file_get_contents($value) : '');
        $data = json_decode($json, true);

        if (!is_array($data) || empty($data['client_email']) || empty($data['private_key'])) {
            Log::warning('Firebase: FIREBASE_CREDENTIALS is not a readable service-account JSON; push is off.');

            return null;
        }

        return $this->credentials = $data;
    }

    private function projectId(): ?string
    {
        $id = config('services.firebase.project_id') ?: ($this->credentials()['project_id'] ?? null);

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * FCM v1 says a token is gone with 404 NOT_FOUND / errorCode UNREGISTERED,
     * or 400 INVALID_ARGUMENT naming the token. Any other 400 is our bug — not
     * a reason to delete someone's token.
     */
    private function isDeadToken(int $status, array $error): bool
    {
        $codes = collect($error['details'] ?? [])->pluck('errorCode')->filter()->all();

        if ($status === 404 || in_array('UNREGISTERED', $codes, true)) {
            return true;
        }

        return $status === 400 && str_contains(strtolower((string) ($error['message'] ?? '')), 'registration token');
    }

    /** FCM `data` must be string → string. Nested values become JSON. */
    private function stringMap(array $payload): array
    {
        return collect($payload)
            ->reject(fn ($v) => $v === null)
            ->map(fn ($v) => is_scalar($v) ? (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v) : json_encode($v))
            ->all();
    }

    /** "<p>Hi&nbsp;<b>all</b></p><p>Bye</p>" → "Hi all Bye", cut to `$max` characters. */
    private function plainText(mixed $value, int $max): string
    {
        $text = preg_replace('/<\/(p|div|li|h[1-6])>|<br\s*\/?>/i', ' ', (string) $value);
        $text = html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $text)));

        return Str::limit($text, $max);
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
