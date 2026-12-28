<?php

namespace App\Http\Controllers;

use App\Models\UserStoreRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The composer's pickers for a "roles" post: which roles exist and in which
 * stores, with how many people each. Built from user_store_roles (the copy of
 * pizzasys's role assignments this service keeps). Admin-only through
 * pizzasys rules on these routes.
 */
class AnnouncementAudienceController extends Controller
{
    /** GET /announcements/audience/roles — `[{ name, users_count }]`, A–Z. */
    public function roles(Request $request): JsonResponse
    {
        $this->requireRule($request);

        return response()->json([
            'data' => UserStoreRole::query()
                ->where('active', true)
                ->selectRaw('role_name as name, count(distinct user_id) as users_count')
                ->groupBy('role_name')
                ->orderBy('role_name')
                ->get()
                ->map(fn ($r) => ['name' => $r->name, 'users_count' => (int) $r->users_count]),
        ]);
    }

    /**
     * GET /announcements/audience/stores?role[]=... — `[{ id, users_count }]`:
     * the stores where those roles (all roles when none given) are held.
     * Store ids only; names live in pizzasys. People with a role for all
     * stores aren't tied to a store, so they aren't counted here.
     */
    public function stores(Request $request): JsonResponse
    {
        $this->requireRule($request);

        $roles = array_values(array_filter((array) $request->input('role', []), 'is_string'));

        return response()->json([
            'data' => UserStoreRole::query()
                ->where('active', true)
                ->whereNotNull('store_id')
                ->where('store_id', '!=', 'all')
                ->when($roles !== [], fn ($q) => $q->whereIn('role_name', $roles))
                ->selectRaw('store_id as id, count(distinct user_id) as users_count')
                ->groupBy('store_id')
                ->orderBy('store_id')
                ->get()
                ->map(fn ($r) => ['id' => (string) $r->id, 'users_count' => (int) $r->users_count]),
        ]);
    }

    /** Same guard as the recipients list: never open just because no rule exists. */
    private function requireRule(Request $request): void
    {
        $grantedBy = data_get((array) $request->attributes->get('authz_ext', []), 'granted_by');
        abort_if($grantedBy === 'no-rule-allowed', 403, 'This list needs a pizzasys rule for this route.');
    }
}
