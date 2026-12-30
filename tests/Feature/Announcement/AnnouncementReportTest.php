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

    public function test_the_admin_list_carries_every_count_even_when_hidden_from_users(): void
    {
        $this->announcement->saveSettings(['show_likes_count' => false]);

        $this->getJson('/api/announcements', $this->headers())
            ->assertOk()
            ->assertJsonPath('data.0.likes_count', 1)
            ->assertJsonPath('data.0.comments_count', 3)
            ->assertJsonPath('data.0.views_count', 2)
            ->assertJsonPath('data.0.settings.show_likes_count', false)
            ->assertJsonPath('data.0.mentions', [])
            ->assertJsonPath('data.0.items', []);
    }

    public function test_one_endpoint_returns_the_whole_report_with_every_list_on_page_one(): void
    {
        $this->report($this->announcement->id)
            ->assertOk()
            ->assertJsonPath('announcement.title', 'Report me')
            ->assertJsonPath('summary.audience_count', 4)
            ->assertJsonPath('summary.views_count', 2)
            ->assertJsonPath('summary.view_rate', 50)
            ->assertJsonPath('summary.likes_count', 1)
            ->assertJsonPath('summary.comments_count', 3)
            ->assertJsonPath('summary.commenters_count', 2)
            ->assertJsonPath('summary.poll_voters', null)
            ->assertJsonPath('viewers.meta.total', 2)
            ->assertJsonPath('unseen.meta.total', 2)
            ->assertJsonPath('likers.data.0.name', 'Ahmad')
            ->assertJsonPath('comments.meta.total', 3)
            ->assertJsonPath('comments.top_commenters.0.user.name', 'Ahmad')
            ->assertJsonPath('comments.top_commenters.0.comments_count', 2)
            ->assertJsonPath('items', []);
    }

    public function test_per_page_limits_every_list_and_list_with_page_returns_the_next_page(): void
    {
        $this->report("{$this->announcement->id}?per_page=1")
            ->assertOk()
            ->assertJsonCount(1, 'viewers.data')
            ->assertJsonPath('viewers.meta.per_page', 1)
            ->assertJsonPath('viewers.meta.last_page', 2)
            ->assertJsonCount(1, 'comments.data');

        $first = $this->report("{$this->announcement->id}?list=viewers&per_page=1")->assertOk()->json('data.0.id');
        $second = $this->report("{$this->announcement->id}?list=viewers&per_page=1&page=2")
            ->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonMissingPath('summary')
            ->json('data.0.id');

        $this->assertEqualsCanonicalizing([10, 11], [$first, $second]);
    }

    public function test_per_page_has_a_ceiling(): void
    {
        $this->report("{$this->announcement->id}?per_page=500")->assertUnprocessable()->assertJsonValidationErrors('per_page');
    }

    public function test_the_unseen_list(): void
    {
        $unseen = collect($this->report("{$this->announcement->id}?list=unseen")->assertOk()->json('data'))->pluck('name')->all();

        $this->assertSame(['Dana', 'Omar'], $unseen);
    }

    public function test_the_store_filter_limits_every_count_to_that_stores_users(): void
    {
        UserStoreRole::create(['id' => 1, 'user_id' => 10, 'store_id' => 'S1', 'role_name' => 'Staff']);
        UserStoreRole::create(['id' => 2, 'user_id' => 11, 'store_id' => 'S2', 'role_name' => 'Staff']);

        $this->report("{$this->announcement->id}?store_id=S1")
            ->assertOk()
            ->assertJsonPath('summary.audience_count', 1)
            ->assertJsonPath('summary.views_count', 1)
            ->assertJsonPath('summary.comments_count', 2)
            ->assertJsonPath('viewers.meta.total', 1);
    }

    public function test_the_date_filter_counts_only_events_inside_the_range(): void
    {
        AnnouncementUserState::query()->where('user_id', 11)->update(['seen_at' => now()->subDays(10)]);

        $this->report("{$this->announcement->id}?from=".now()->subDay()->toDateString())
            ->assertOk()
            ->assertJsonPath('summary.views_count', 1);
    }

    public function test_poll_results_show_everything_to_the_admin_even_when_hidden_from_users(): void
    {
        $poll = AnnouncementPoll::create(['announcement_id' => $this->announcement->id, 'question' => 'Q?', 'show_results' => false]);
        $yes = $poll->options()->create(['label' => 'Yes', 'position' => 0]);
        $no = $poll->options()->create(['label' => 'No', 'position' => 1]);
        AnnouncementPollVote::create(['poll_id' => $poll->id, 'option_id' => $yes->id, 'user_id' => 10]);
        AnnouncementPollVote::create(['poll_id' => $poll->id, 'option_id' => $no->id, 'user_id' => 11]);

        $this->report($this->announcement->id)
            ->assertOk()
            ->assertJsonPath('summary.poll_voters', 2)
            ->assertJsonPath('items.0.type', 'poll')
            ->assertJsonPath('items.0.show_results', false)
            ->assertJsonPath('items.0.total_voters', 2)
            ->assertJsonPath('items.0.not_voted_count', 2)
            ->assertJsonPath('items.0.options.0.votes_count', 1)
            ->assertJsonPath('items.0.options.0.percent', 50)
            ->assertJsonPath('items.0.voters.meta.total', 2)
            ->assertJsonPath('items.0.not_voted.meta.total', 2);

        $this->report("{$this->announcement->id}?list=voters&option_id={$yes->id}")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.name', 'Ahmad')
            ->assertJsonPath('data.0.option_label', 'Yes');

        $notVoted = collect($this->report("{$this->announcement->id}?list=not_voted")->assertOk()->json('data'))->pluck('name')->all();
        $this->assertSame(['Dana', 'Omar'], $notVoted);
    }

    public function test_a_post_without_a_poll_has_no_poll_lists(): void
    {
        $this->report("{$this->announcement->id}?list=voters")->assertNotFound();
    }

    public function test_a_list_exports_as_csv_with_every_row(): void
    {
        $response = $this->get("/api/announcements/reports/{$this->announcement->id}?format=csv&list=viewers&per_page=1", $this->headers());

        $response->assertOk()->assertDownload("announcement-{$this->announcement->id}-viewers.csv");

        $lines = array_values(array_filter(explode("\n", $response->streamedContent())));
        $this->assertSame('id,name,email,seen_at', $lines[0]);
        $this->assertCount(3, $lines); // the header and both viewers, whatever per_page says
    }

    public function test_comments_export_as_csv_with_author_names(): void
    {
        $content = $this->get("/api/announcements/reports/{$this->announcement->id}?format=csv&list=comments", $this->headers())
            ->assertOk()
            ->streamedContent();

        $this->assertStringStartsWith('id,user_id,user_name,body,media_type,likes_count,created_at', $content);
        $this->assertStringContainsString('Ahmad', $content);
    }

    public function test_invalid_filters_are_rejected(): void
    {
        $this->report('overview?from=2026-12-10&to=2026-12-01')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->report('overview?format=xlsx')->assertUnprocessable()->assertJsonValidationErrors('format');
        $this->report("{$this->announcement->id}?format=csv")->assertUnprocessable()->assertJsonValidationErrors('list');
        $this->report("{$this->announcement->id}?list=everything")->assertUnprocessable()->assertJsonValidationErrors('list');
    }
}
