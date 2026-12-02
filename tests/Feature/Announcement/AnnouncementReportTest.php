<?php

namespace Tests\Feature\Announcement;

use App\Models\Announcement;
use App\Models\AnnouncementComment;
use App\Models\AnnouncementPoll;
use App\Models\AnnouncementPollVote;
use App\Models\AnnouncementUserState;
use App\Models\User;
use App\Models\UserStoreRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

class AnnouncementReportTest extends TestCase
{
    use FakesAuthServer, RefreshDatabase;

    private Announcement $announcement;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeAuthServer(); // user 9, Dana
        User::create(['id' => 10, 'name' => 'Ahmad', 'email' => 'ahmad@example.com']);
        User::create(['id' => 11, 'name' => 'Sara', 'email' => 'sara@example.com']);
        User::create(['id' => 12, 'name' => 'Omar', 'email' => 'omar@example.com']);

        $this->announcement = Announcement::create(['title' => 'Report me', 'body' => 'B']);

        // Seen by 10 and 11; liked by 10; commented by 10 twice and 11 once.
        foreach ([10, 11] as $userId) {
            AnnouncementUserState::create(['announcement_id' => $this->announcement->id, 'user_id' => $userId, 'seen_at' => now()]);
        }
        $this->announcement->likes()->create(['user_id' => 10]);
        foreach ([10, 10, 11] as $userId) {
            AnnouncementComment::create(['announcement_id' => $this->announcement->id, 'user_id' => $userId, 'body' => 'c']);
        }
    }

    private function report(string $path)
    {
        return $this->getJson("/api/announcements/reports/{$path}", $this->headers());
    }

    public function test_overview_totals_and_top_announcements(): void
    {
        Announcement::create(['title' => 'Quiet', 'body' => 'B', 'is_active' => false]);

        $this->report('overview')
            ->assertOk()
            ->assertJsonPath('announcements.total', 2)
            ->assertJsonPath('announcements.live', 1)
            ->assertJsonPath('announcements.inactive', 1)
            ->assertJsonPath('engagement.views', 2)
            ->assertJsonPath('engagement.likes', 1)
            ->assertJsonPath('engagement.comments', 3)
            ->assertJsonPath('top_announcements.0.title', 'Report me')
            ->assertJsonPath('top_announcements.0.views_count', 2);
    }

    public function test_summary_counts_for_one_announcement(): void
    {
        $this->report($this->announcement->id)
            ->assertOk()
            ->assertJsonPath('audience_count', 4)
            ->assertJsonPath('views_count', 2)
            ->assertJsonPath('view_rate', 50)
            ->assertJsonPath('likes_count', 1)
            ->assertJsonPath('comments_count', 3)
            ->assertJsonPath('commenters_count', 2)
            ->assertJsonPath('poll_voters', null);
    }

    public function test_viewers_seen_and_unseen(): void
    {
        $seen = collect($this->report("{$this->announcement->id}/viewers")->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        $this->assertSame([10, 11], $seen);

        $unseen = collect($this->report("{$this->announcement->id}/viewers?status=unseen")->assertOk()->json('data'))->pluck('name')->all();
        $this->assertSame(['Dana', 'Omar'], $unseen);
    }

    public function test_likers_and_comments_with_top_commenters(): void
    {
        $this->report("{$this->announcement->id}/likers")
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.name', 'Ahmad');

        $this->report("{$this->announcement->id}/comments")
            ->assertOk()
            ->assertJsonPath('comments.total', 3)
            ->assertJsonPath('top_commenters.0.user.name', 'Ahmad')
            ->assertJsonPath('top_commenters.0.comments_count', 2);
    }

    public function test_the_store_filter_limits_every_count_to_that_stores_users(): void
    {
        UserStoreRole::create(['id' => 1, 'user_id' => 10, 'store_id' => 'S1', 'role_name' => 'Staff']);
        UserStoreRole::create(['id' => 2, 'user_id' => 11, 'store_id' => 'S2', 'role_name' => 'Staff']);

        $this->report("{$this->announcement->id}?store_id=S1")
            ->assertOk()
            ->assertJsonPath('audience_count', 1)
            ->assertJsonPath('views_count', 1)
            ->assertJsonPath('comments_count', 2);
    }

    public function test_the_date_filter_counts_only_events_inside_the_range(): void
    {
        AnnouncementUserState::query()->where('user_id', 11)->update(['seen_at' => now()->subDays(10)]);

        $this->report("{$this->announcement->id}?from=".now()->subDay()->toDateString())
            ->assertOk()
            ->assertJsonPath('views_count', 1);
    }

    public function test_poll_results_show_everything_to_the_admin_even_when_hidden_from_users(): void
    {
        $poll = AnnouncementPoll::create(['announcement_id' => $this->announcement->id, 'question' => 'Q?', 'results_visibility' => 'hidden']);
        $yes = $poll->options()->create(['label' => 'Yes', 'position' => 0]);
        $no = $poll->options()->create(['label' => 'No', 'position' => 1]);
        AnnouncementPollVote::create(['poll_id' => $poll->id, 'option_id' => $yes->id, 'user_id' => 10]);
        AnnouncementPollVote::create(['poll_id' => $poll->id, 'option_id' => $no->id, 'user_id' => 11]);

        $this->report("{$this->announcement->id}/poll")
            ->assertOk()
            ->assertJsonPath('total_voters', 2)
            ->assertJsonPath('not_voted_count', 2)
            ->assertJsonPath('options.0.votes_count', 1)
            ->assertJsonPath('options.0.percent', 50);

        $this->report("{$this->announcement->id}/poll/voters?option_id={$yes->id}")
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.name', 'Ahmad')
            ->assertJsonPath('data.0.option_label', 'Yes');

        $notVoted = collect($this->report("{$this->announcement->id}/poll/voters?status=not_voted")->assertOk()->json('data'))->pluck('name')->all();
        $this->assertSame(['Dana', 'Omar'], $notVoted);
    }

    public function test_a_post_without_a_poll_has_no_poll_report(): void
    {
        $this->report("{$this->announcement->id}/poll")->assertNotFound();
    }

    public function test_lists_export_as_csv(): void
    {
        $response = $this->get("/api/announcements/reports/{$this->announcement->id}/viewers?format=csv", $this->headers());

        $response->assertOk()->assertDownload("announcement-{$this->announcement->id}-seen.csv");

        $lines = array_values(array_filter(explode("\n", $response->streamedContent())));
        $this->assertSame('id,name,email,seen_at', $lines[0]);
        $this->assertCount(3, $lines);
    }

    public function test_comments_export_as_csv_with_author_names(): void
    {
        $content = $this->get("/api/announcements/reports/{$this->announcement->id}/comments?format=csv", $this->headers())
            ->assertOk()
            ->streamedContent();

        $this->assertStringStartsWith('id,user_id,user_name,body,media_type,likes_count,created_at', $content);
        $this->assertStringContainsString('Ahmad', $content);
    }

    public function test_invalid_filters_are_rejected(): void
    {
        $this->report('overview?from=2026-12-10&to=2026-12-01')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->report('overview?format=xlsx')->assertUnprocessable()->assertJsonValidationErrors('format');
    }
}
