<?php

namespace Tests\Feature\Announcement;

use App\Jobs\AnnounceScheduledAnnouncementJob;
use App\Models\AnnouncementQuestion;
use App\Models\AnnouncementUserState;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * "Remind me later" on the popup: the post leaves the caller's popup for an
 * hour, then comes back without the button. Once per person and post, only
 * while it's in their popup, and only when settings.allow_snooze (default on).
 * The caller is Dana (9).
 */
class AnnouncementSnoozeTest extends TestCase
{
    use FakesAuthServer, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-30 10:00:00');
        Queue::fake([AnnounceScheduledAnnouncementJob::class]);
        $this->fakeAuthServer(); // user 9, Dana
        User::create(['id' => 10, 'name' => 'Ahmad', 'email' => 'ahmad@example.com']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function create(array $extra = []): int
    {
        return $this->postJson('/api/announcements', $extra + ['title' => 'Hello', 'body' => 'World'], $this->headers())
            ->assertCreated()->json('id');
    }

    private function snooze(int ...$ids)
    {
        return $this->postJson('/api/announcements/snooze', ['announcement_ids' => $ids], $this->headers());
    }

    private function popup(): array
    {
        return collect($this->getJson('/api/announcements/unseen', $this->headers())->assertOk()->json())->keyBy('id')->all();
    }

    private function seen(int $id): void
    {
        $this->postJson('/api/announcements/mark-seen', ['announcement_ids' => [$id]], $this->headers())->assertSuccessful();
    }

    public function test_snooze_is_on_by_default_and_offered_in_the_popup(): void
    {
        $id = $this->create();

        $this->getJson("/api/announcements/{$id}", $this->headers())->assertOk()->assertJsonPath('settings.allow_snooze', true);
        $this->assertTrue($this->popup()[$id]['can_snooze']);
        $this->assertNull($this->popup()[$id]['snoozed_until']);
    }

    public function test_a_snoozed_post_comes_back_after_an_hour_without_the_button(): void
    {
        $id = $this->create();

        $this->snooze($id)->assertOk()
            ->assertJsonPath('snoozed', [['announcement_id' => $id, 'snoozed_until' => '2026-12-30T11:00:00.000000Z']])
            ->assertJsonPath('skipped', []);

        $this->assertArrayNotHasKey($id, $this->popup());

        Carbon::setTestNow('2026-12-30 10:59:00');
        $this->assertArrayNotHasKey($id, $this->popup(), 'still snoozed');

        Carbon::setTestNow('2026-12-30 11:00:01');
        $item = $this->popup()[$id];
        $this->assertFalse($item['can_snooze'], 'once only');
        $this->assertFalse($item['seen']);

        $this->snooze($id)->assertUnprocessable()
            ->assertJsonValidationErrors(['announcement_ids' => 'You already snoozed this announcement once.'])
            ->assertJsonPath('skipped.0.reason', 'already_snoozed');
    }

    public function test_it_is_in_the_feed_while_snoozed(): void
    {
        $id = $this->create();
        $this->snooze($id)->assertOk();

        $this->getJson('/api/announcements/visible', $this->headers())->assertOk()->assertJsonFragment(['id' => $id]);
    }

    public function test_seeing_it_during_the_snooze_finishes_it(): void
    {
        $id = $this->create();
        $this->snooze($id)->assertOk();
        $this->seen($id);

        Carbon::setTestNow('2026-12-30 12:00:00');
        $this->assertArrayNotHasKey($id, $this->popup());
        $this->assertNotNull(AnnouncementUserState::sole()->snoozed_at, 'seeing it keeps the snooze record');
    }

    public function test_it_can_be_turned_off_per_post(): void
    {
        $id = $this->create(['settings' => ['allow_snooze' => false]]);

        $this->assertFalse($this->popup()[$id]['can_snooze']);
        $this->snooze($id)->assertUnprocessable()->assertJsonPath('skipped.0.reason', 'snooze_off');

        $this->putJson("/api/announcements/{$id}", ['settings' => ['allow_snooze' => true]], $this->headers())
            ->assertOk()->assertJsonPath('settings.allow_snooze', true);
        $this->snooze($id)->assertOk();
    }

    public function test_allow_snooze_must_be_a_boolean(): void
    {
        $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B', 'settings' => ['allow_snooze' => 'maybe']], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('settings.allow_snooze');
    }

    public function test_a_post_already_done_cannot_be_snoozed(): void
    {
        $id = $this->create();
        $this->seen($id);

        $this->snooze($id)->assertUnprocessable()->assertJsonPath('skipped.0.reason', 'not_in_popup');
    }

    public function test_a_seen_post_with_an_unanswered_required_question_can_be_snoozed(): void
    {
        $id = $this->create(['items' => [['type' => 'question', 'text' => 'What will you change this week?', 'required' => true]]]);
        $this->seen($id);
        $this->assertArrayHasKey($id, $this->popup(), 'held by the question');

        $this->snooze($id)->assertOk();
        $this->assertArrayNotHasKey($id, $this->popup());

        // Answered during the snooze: done.
        $questionId = AnnouncementQuestion::query()->where('announcement_id', $id)->value('id');
        $this->putJson("/api/announcements/{$id}/questions/{$questionId}/answer", ['answer' => 'Clean the oven every night'], $this->headers())->assertOk();
        Carbon::setTestNow('2026-12-30 12:00:00');
        $this->assertArrayNotHasKey($id, $this->popup());
    }

    public function test_a_post_not_in_their_popup_or_missing_is_refused(): void
    {
        $id = $this->create(['audience' => 'users', 'recipient_user_ids' => [10], 'include_author' => false]);
        // The author can open it, but it's not in their popup.
        $this->snooze($id)->assertUnprocessable()->assertJsonPath('skipped.0.reason', 'not_in_popup');

        $this->snooze(999)->assertNotFound();
    }

    public function test_a_post_that_is_not_live_is_skipped(): void
    {
        $id = $this->create(['is_active' => false]);

        $this->snooze($id)->assertUnprocessable()->assertJsonPath('skipped.0.reason', 'not_in_popup');
    }

    public function test_snooze_all_snoozes_what_it_can_and_says_why_not_for_the_rest(): void
    {
        $a = $this->create(['title' => 'A']);
        $b = $this->create(['title' => 'B']);
        $off = $this->create(['title' => 'Off', 'settings' => ['allow_snooze' => false]]);
        $again = $this->create(['title' => 'Again']);
        $this->snooze($again)->assertOk();

        $this->snooze($a, $b, $off, $again)->assertOk()
            ->assertJsonPath('snoozed.*.announcement_id', [$a, $b])
            ->assertJsonPath('skipped', [
                ['announcement_id' => $off, 'reason' => 'snooze_off'],
                ['announcement_id' => $again, 'reason' => 'already_snoozed'],
            ]);

        // Only the post that can't be snoozed is left in the popup.
        $this->assertSame([$off], array_keys($this->popup()));

        Carbon::setTestNow('2026-12-30 11:00:01');
        $popup = $this->popup();
        $this->assertSame([$a, $b, $off, $again], array_keys($popup), "all back after the hour");
        $this->assertFalse($popup[$a]['can_snooze'] || $popup[$b]['can_snooze']);
    }

    public function test_the_list_is_validated(): void
    {
        $this->postJson('/api/announcements/snooze', [], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('announcement_ids');
        $this->postJson('/api/announcements/snooze', ['announcement_ids' => range(1, 101)], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('announcement_ids');
        $this->postJson('/api/announcements/snooze', ['announcement_ids' => [1, 1]], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('announcement_ids.0');
    }

    public function test_one_missing_post_fails_the_whole_list(): void
    {
        $id = $this->create();

        $this->snooze($id, 999)->assertNotFound();
        $this->assertTrue($this->popup()[$id]['can_snooze'], 'nothing snoozed');
    }

    public function test_the_report_shows_who_snoozed(): void
    {
        $id = $this->create();
        $this->snooze($id)->assertOk();

        $this->getJson("/api/announcements/reports/{$id}", $this->headers())->assertOk()
            ->assertJsonPath('summary.snoozed_count', 1)
            ->assertJsonPath('snoozed.meta.total', 1)
            ->assertJsonPath('snoozed.data.0.id', 9)
            ->assertJsonPath('snoozed.data.0.seen_at', null);

        $this->getJson("/api/announcements/reports/{$id}?list=snoozed", $this->headers())->assertOk()
            ->assertJsonPath('data.0.name', 'Dana');

        $csv = $this->get("/api/announcements/reports/{$id}?format=csv&list=snoozed", $this->headers())->assertOk()->streamedContent();
        $this->assertStringStartsWith("id,name,email,snoozed_at,seen_at\n9,Dana,dana@example.com,", $csv);
    }
}
