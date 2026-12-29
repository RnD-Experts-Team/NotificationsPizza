<?php

namespace Tests\Feature\Announcement;

use App\Models\Announcement;
use App\Models\AnnouncementComment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * pizzasys allows any user through a route it has no rule for. The admin
 * comment delete must not be open that way: it needs a real rule (or a super
 * role). Its own class because Http::fake() can't be swapped mid-test.
 */
class AnnouncementModeratorRuleTest extends TestCase
{
    use RefreshDatabase;

    private function fakePizzasys(string $grantedBy): void
    {
        config([
            'services.auth_server.base_url' => 'http://auth.test',
            'services.auth_server.verify_path' => '/api/v1/auth/token-verify',
            'services.auth_server.service_name' => 'Notifications',
            'services.auth_server.call_token' => 'service-token',
        ]);

        Http::preventStrayRequests();
        Http::fake(['auth.test/*' => Http::response([
            'active' => true,
            'subject_type' => 'user',
            'user' => ['id' => 9, 'name' => 'Dana'],
            'roles' => [],
            'permissions' => [],
            'ext' => ['authorized' => true, 'granted_by' => $grantedBy],
        ])]);
    }

    private function commentByAnotherUser(): AnnouncementComment
    {
        User::create(['id' => 9, 'name' => 'Dana', 'email' => 'dana@example.com']);
        User::create(['id' => 10, 'name' => 'Ahmad', 'email' => 'ahmad@example.com']);
        $announcement = Announcement::create(['title' => 'A', 'body' => 'B']);

        return AnnouncementComment::create(['announcement_id' => $announcement->id, 'user_id' => 10, 'body' => 'x']);
    }

    private function deleteAsAdmin(AnnouncementComment $comment)
    {
        return $this->deleteJson("/api/announcements/admin/comments/{$comment->id}", [], [
            'Authorization' => 'Bearer 1|test-token',
            'Accept' => 'application/json',
        ]);
    }

    public function test_allowed_only_because_pizzasys_has_no_rule_is_refused(): void
    {
        $this->fakePizzasys('no-rule-allowed');
        $comment = $this->commentByAnotherUser();

        $this->deleteAsAdmin($comment)->assertForbidden();
        $this->assertModelExists($comment);
    }

    public function test_a_super_role_passes(): void
    {
        $this->fakePizzasys('super-role');
        $comment = $this->commentByAnotherUser();

        $this->deleteAsAdmin($comment)->assertOk();
        $this->assertModelMissing($comment);
    }

    public function test_the_recipients_list_is_refused_when_pizzasys_has_no_rule(): void
    {
        $this->fakePizzasys('no-rule-allowed');
        User::create(['id' => 9, 'name' => 'Dana', 'email' => 'dana@example.com']);
        $announcement = Announcement::create(['title' => 'A', 'body' => 'B', 'targeted' => true]);

        $this->getJson("/api/announcements/{$announcement->id}/recipients", [
            'Authorization' => 'Bearer 1|test-token',
            'Accept' => 'application/json',
        ])->assertForbidden();
    }
}
