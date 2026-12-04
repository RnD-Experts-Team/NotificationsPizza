<?php

namespace Tests\Feature\Announcement;

use App\Models\Announcement;
use App\Models\AnnouncementPoll;
use App\Models\AnnouncementPollVote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

class AnnouncementPollTest extends TestCase
{
    use FakesAuthServer, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeAuthServer();
    }

    /** Creates a post with a poll through the API; returns [announcement id, option ids]. */
    private function createPoll(array $poll = []): array
    {
        $response = $this->postJson('/api/announcements', [
            'title' => 'Lunch',
            'body' => 'Vote',
            'poll' => array_merge(['question' => 'Which day?', 'options' => ['Sun', 'Mon', 'Tue']], $poll),
        ], $this->headers())->assertCreated();

        return [$response->json('id'), collect($response->json('poll.options'))->pluck('id')->all()];
    }

    private function vote(int $announcementId, array $optionIds)
    {
        return $this->putJson("/api/announcements/{$announcementId}/poll/vote", ['option_ids' => $optionIds], $this->headers());
    }

    private function userView(int $announcementId): array
    {
        return $this->getJson("/api/announcements/{$announcementId}", $this->headers())->assertOk()->json('poll');
    }

    public function test_a_post_can_be_created_with_a_poll_and_defaults(): void
    {
        $this->postJson('/api/announcements', [
            'title' => 'Lunch', 'body' => 'Vote',
            'poll' => ['question' => 'Which day?', 'options' => ['Sun', 'Mon']],
        ], $this->headers())
            ->assertCreated()
            ->assertJsonPath('poll.question', 'Which day?')
            ->assertJsonPath('poll.allow_multiple', false)
            ->assertJsonPath('poll.min_choices', 1)
            ->assertJsonPath('poll.max_choices', 1)
            ->assertJsonPath('poll.show_results', true)
            ->assertJsonPath('poll.show_results_before_vote', false)
            ->assertJsonPath('poll.show_voters', false)
            ->assertJsonPath('poll.allow_vote_change', true)
            ->assertJsonPath('poll.options.0.label', 'Sun')
            ->assertJsonPath('poll.options.1.label', 'Mon');
    }

    public function test_a_post_without_a_poll_has_poll_null(): void
    {
        $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B'], $this->headers())
            ->assertCreated()
            ->assertJsonPath('poll', null);
    }

    public function test_after_vote_hides_counts_until_the_user_votes(): void
    {
        [$id, $options] = $this->createPoll();

        $before = $this->userView($id);
        $this->assertFalse($before['can_see_results']);
        $this->assertNull($before['total_voters']);
        $this->assertNull($before['options'][0]['votes_count']);

        $this->vote($id, [$options[1]])
            ->assertOk()
            ->assertJsonPath('can_see_results', true)
            ->assertJsonPath('total_voters', 1)
            ->assertJsonPath('my_option_ids', [$options[1]])
            ->assertJsonPath('options.1.votes_count', 1);
    }

    public function test_before_vote_shows_counts_before_voting_and_no_results_without_a_close_time_never_does(): void
    {
        [$always] = $this->createPoll(['show_results_before_vote' => true]);
        $this->assertTrue($this->userView($always)['can_see_results']);

        [$hidden, $options] = $this->createPoll(['show_results' => false]);
        $this->vote($hidden, [$options[0]])->assertOk()->assertJsonPath('can_see_results', false)->assertJsonPath('total_voters', null);
    }

    public function test_before_vote_needs_show_results(): void
    {
        $this->postJson('/api/announcements', [
            'title' => 'A', 'body' => 'B',
            'poll' => ['question' => 'Q', 'options' => ['a', 'b'], 'show_results' => false, 'show_results_before_vote' => true],
        ], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('poll.show_results_before_vote');
    }

    public function test_hidden_results_show_once_closed(): void
    {
        [$id, $options] = $this->createPoll(['show_results' => false, 'closes_at' => now()->addHour()->toIso8601String()]);
        $this->vote($id, [$options[0]])->assertOk()->assertJsonPath('can_see_results', false);

        AnnouncementPoll::query()->update(['closes_at' => now()->subMinute()]);

        $this->assertTrue($this->userView($id)['can_see_results']);
    }

    public function test_the_visible_list_carries_the_users_poll_view(): void
    {
        [$id, $options] = $this->createPoll();
        $this->vote($id, [$options[0]])->assertOk();

        $this->getJson('/api/announcements/visible', $this->headers())
            ->assertOk()
            ->assertJsonPath('0.poll.my_option_ids', [$options[0]])
            ->assertJsonPath('0.poll.options.0.votes_count', 1);
    }

    public function test_single_choice_takes_exactly_one_option(): void
    {
        [$id, $options] = $this->createPoll();

        $this->vote($id, [$options[0], $options[1]])->assertUnprocessable()->assertJsonValidationErrors('option_ids');
    }

    public function test_a_vote_is_replaced_not_added_and_resending_is_harmless(): void
    {
        [$id, $options] = $this->createPoll();

        $this->vote($id, [$options[0]])->assertOk();
        $this->vote($id, [$options[0]])->assertOk();
        $this->vote($id, [$options[2]])->assertOk()->assertJsonPath('my_option_ids', [$options[2]]);

        $this->assertSame(1, AnnouncementPollVote::count());
    }

    public function test_changing_a_vote_can_be_forbidden(): void
    {
        [$id, $options] = $this->createPoll(['allow_vote_change' => false]);

        $this->vote($id, [$options[0]])->assertOk();
        $this->vote($id, [$options[0]])->assertOk();
        $this->vote($id, [$options[1]])->assertUnprocessable()->assertJsonValidationErrors('option_ids');
    }

    public function test_multiple_choice_respects_min_and_max(): void
    {
        [$id, $options] = $this->createPoll(['min_choices' => 2, 'max_choices' => 2]);

        $this->vote($id, [$options[0]])->assertUnprocessable();
        $this->vote($id, $options)->assertUnprocessable();
        $this->vote($id, [$options[0], $options[2]])->assertOk()->assertJsonPath('my_option_ids', [$options[0], $options[2]]);
    }

    public function test_an_option_from_another_poll_is_rejected(): void
    {
        [$first] = $this->createPoll();
        [, $otherOptions] = $this->createPoll();

        $this->vote($first, [$otherOptions[0]])->assertUnprocessable()->assertJsonValidationErrors('option_ids.0');
    }

    public function test_a_closed_poll_or_inactive_post_takes_no_votes(): void
    {
        [$id, $options] = $this->createPoll();
        AnnouncementPoll::query()->update(['closes_at' => now()->subMinute()]);
        $this->vote($id, [$options[0]])->assertUnprocessable();

        [$inactive, $inactiveOptions] = $this->createPoll();
        Announcement::whereKey($inactive)->update(['is_active' => false]);
        $this->vote($inactive, [$inactiveOptions[0]])->assertUnprocessable();
    }

    public function test_a_vote_can_be_removed_unless_vote_changes_are_off(): void
    {
        [$id, $options] = $this->createPoll();
        $this->vote($id, [$options[0]])->assertOk();

        $this->deleteJson("/api/announcements/{$id}/poll/vote", [], $this->headers())
            ->assertOk()
            ->assertJsonPath('my_option_ids', []);

        [$locked, $lockedOptions] = $this->createPoll(['allow_vote_change' => false]);
        $this->vote($locked, [$lockedOptions[0]])->assertOk();
        $this->deleteJson("/api/announcements/{$locked}/poll/vote", [], $this->headers())->assertUnprocessable();
    }

    public function test_answers_lock_once_someone_voted_but_other_fields_still_change(): void
    {
        [$id, $options] = $this->createPoll();
        $this->vote($id, [$options[0]])->assertOk();

        $this->putJson("/api/announcements/{$id}", ['poll' => ['options' => ['X', 'Y']]], $this->headers())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('poll.options');

        $this->putJson("/api/announcements/{$id}", ['poll' => ['question' => 'Which weekday?']], $this->headers())
            ->assertOk()
            ->assertJsonPath('poll.question', 'Which weekday?');
    }

    public function test_answers_can_change_before_anyone_votes(): void
    {
        [$id] = $this->createPoll();

        $this->putJson("/api/announcements/{$id}", ['poll' => ['options' => ['X', 'Y']]], $this->headers())
            ->assertOk()
            ->assertJsonCount(2, 'poll.options')
            ->assertJsonPath('poll.options.0.label', 'X');
    }

    public function test_sending_poll_null_removes_the_poll(): void
    {
        [$id] = $this->createPoll();

        $this->putJson("/api/announcements/{$id}", ['poll' => null], $this->headers())
            ->assertOk()
            ->assertJsonPath('poll', null);

        $this->assertSame(0, AnnouncementPoll::count());
    }

    public function test_max_choices_null_makes_it_multiple_choice_without_a_limit(): void
    {
        [$id, $options] = $this->createPoll();

        $this->putJson("/api/announcements/{$id}", ['poll' => ['max_choices' => null]], $this->headers())
            ->assertOk()
            ->assertJsonPath('poll.allow_multiple', true)
            ->assertJsonPath('poll.max_choices', null);

        $this->vote($id, $options)->assertOk();
    }

    public function test_a_min_above_the_default_single_choice_max_is_rejected(): void
    {
        $this->postJson('/api/announcements', [
            'title' => 'A', 'body' => 'B',
            'poll' => ['question' => 'Q', 'options' => ['a', 'b', 'c'], 'min_choices' => 2],
        ], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('poll.max_choices');
    }

    public function test_invalid_choice_limits_are_rejected(): void
    {
        $this->postJson('/api/announcements', [
            'title' => 'A', 'body' => 'B',
            'poll' => ['question' => 'Q', 'options' => ['a', 'b'], 'min_choices' => 2, 'max_choices' => 3],
        ], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('poll.max_choices');
    }

    public function test_the_option_count_limit_comes_from_config(): void
    {
        config(['services.announcements.poll.max_options' => 2]);

        $this->postJson('/api/announcements', [
            'title' => 'A', 'body' => 'B', 'poll' => ['question' => 'Q', 'options' => ['a', 'b', 'c']],
        ], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('poll.options');
    }

    public function test_voter_names_are_shown_only_when_the_poll_allows_it(): void
    {
        [$private, $privateOptions] = $this->createPoll();
        $this->vote($private, [$privateOptions[0]])->assertOk();
        $this->getJson("/api/announcements/{$private}/poll/voters", $this->headers())->assertForbidden();

        [$public, $publicOptions] = $this->createPoll(['show_voters' => true]);
        User::create(['id' => 10, 'name' => 'Ahmad', 'email' => 'a@example.com']);
        AnnouncementPollVote::create(['poll_id' => AnnouncementPoll::where('announcement_id', $public)->value('id'), 'option_id' => $publicOptions[1], 'user_id' => 10]);

        // show_results: names stay hidden until this user has voted too
        $this->getJson("/api/announcements/{$public}/poll/voters", $this->headers())->assertForbidden();

        $this->vote($public, [$publicOptions[0]])->assertOk();
        $this->getJson("/api/announcements/{$public}/poll/voters?option_id={$publicOptions[1]}", $this->headers())
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.name', 'Ahmad');
    }

    public function test_a_post_without_a_poll_has_no_vote_endpoint(): void
    {
        $announcement = Announcement::create(['title' => 'A', 'body' => 'B']);

        $this->vote($announcement->id, [1])->assertNotFound();
    }
}
