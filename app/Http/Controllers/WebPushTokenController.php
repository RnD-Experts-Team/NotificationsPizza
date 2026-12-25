<?php

namespace App\Http\Controllers;

use App\Http\Requests\WebPushTokenRequest;
use App\Models\WebPushToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

/**
 * The dashboard saves the browser's Firebase token after the user allows
 * notifications, and removes it on logout. A browser shared by two people
 * keeps one token: saving it moves it to whoever is signed in now.
 */
class WebPushTokenController extends Controller
{
    public function store(WebPushTokenRequest $request): JsonResponse
    {
        WebPushToken::query()->updateOrCreate(
            ['token' => $request->validated('token')],
            [
                'user_id' => (int) $request->user()->id,
                'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
                'last_seen_at' => now(),
            ],
        );

        return response()->json(['message' => 'Push notifications are on for this browser.']);
    }

    /** Only the caller's own token: someone else's is left alone (same answer, so nothing leaks). */
    public function destroy(WebPushTokenRequest $request): JsonResponse
    {
        WebPushToken::query()
            ->where('token', $request->validated('token'))
            ->where('user_id', (int) $request->user()->id)
            ->delete();

        return response()->json(['message' => 'Push notifications are off for this browser.']);
    }
}
