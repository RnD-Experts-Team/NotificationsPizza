<?php

namespace App\Http\Controllers;

use App\Http\Requests\Announcement\MentionUserSearchRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;

class AnnouncementMentionController extends Controller
{
    /** The @ picker: users the caller may mention, by name. */
    public function users(MentionUserSearchRequest $request): JsonResponse
    {
        $data = $request->validated();
        $term = '%'.addcslashes($data['q'], '\\%_').'%';

        $users = User::query()
            ->mentionableBy((int) $request->user()->id)
            ->where('name', 'like', $term)
            ->orderBy('name')
            ->limit($data['limit'] ?? 10)
            ->get(['id', 'name']);

        return response()->json(['data' => $users]);
    }
}
