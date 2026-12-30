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

    private function p(array $poll = []): array
    {
        return array_merge(['type' => 'poll', 'question' => 'Which day?', 'options' => ['Sun', 'Mon', 'Tue']], $poll);
    }

    /** Creates a post with a poll through the API; returns [announcement id, option ids, poll id]. */
    private function createPoll(array $poll = []): array
    {
        $response = $this->postJson('/api/announcements', [
            'title' => 'Lunch',
            'body' => 'Vote',
            'items' => [$this->p($poll)],
        ], $this->headers())->assertCreated();

        return [$response->json('id'), collect($response->json('items.0.options'))->pluck('id')->all(), $response->json('items.0.id')];
    }

    private function pollId(int $announcementId, int $index = 0): int
    {
        return (int) AnnouncementPoll::query()->where('announcement_id', $announcementId)->orderBy('position')->orderBy('id')->skip($index)->value('id');
    }

    private function vote(int $announcementId, array $optionIds, ?int $pollId = null)
    {
        $pollId ??= $this->pollId($announcementId);

        return $this->putJson("/api/announcements/{$announcementId}/polls/{$pollId}/vote", ['option_ids' => $optionIds], $this->headers());
    }

    private function userView(int $announcementId): array
    {
        return $this->getJson("/api/announcements/{$announcementId}", $this->headers())->assertOk()->json('items.0');
    }

    private function unseenIds(): array
    {
        return collect($this->getJson('/api/announcements/unseen', $this->headers())->assertOk()->json())->pluck('id')->all();
    }

    public function test_a_post_can_be_created_with_a_poll_and_defaults(): void
    {
        $this->postJson('/api/announcements', [
            'title' => 'Lunch', 'body' => 'Vote',
            'items' => [['type' => 'poll', 'question' => 'Which day?', 'options' => ['Sun', 'Mon']]],
        ], $this->headers())
            ->assertCreated()
            ->assertJsonPath('items.0.type', 'poll')
            ->assertJsonPath('items.0.position', 0)
            ->assertJsonPath('items.0.required', true)
            ->assertJsonPath('items.0.question', 'Which day?')
            ->assertJsonPath('items.0.allow_multiple', false)
            ->assertJsonPath('items.0.min_choices', 1)
            ->assertJsonPath('items.0.max_choices', 1)
            ->assertJsonPath('items.0.show_results', true)
            ->assertJsonPath('items.0.show_results_before_vote', false)
            ->assertJsonPath('items.0.show_voters', false)
            ->assertJsonPath('items.0.allow_vote_change', true)
            ->assertJsonPath('items.0.options.0.label', 'Sun')
            ->assertJsonPath('items.0.options.1.label', 'Mon');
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
            'items' => [$this->p(['options' => ['a', 'b'], 'show_results' => false, 'show_results_before_vote' => true])],
        ], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('items.0.show_results_before_vote');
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
            ->assertJsonPath('0.items.0.my_option_ids', [$options[0]])
            ->assertJsonPath('0.items.0.options.0.votes_count', 1);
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

        // Another post's poll under this post's URL doesn't exist.
        [, , $otherPoll] = $this->createPoll();
        $this->vote($first, [$otherOptions[0]], $otherPoll)->assertNotFound();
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

        $this->deleteJson("/api/announcements/{$id}/polls/{$this->pollId($id)}/vote", [], $this->headers())
            ->assertOk()
            ->assertJsonPath('my_option_ids', []);

        [$locked, $lockedOptions] = $this->createPoll(['allow_vote_change' => false]);
        $this->vote($locked, [$lockedOptions[0]])->assertOk();
        $this->deleteJson("/api/announcements/{$locked}/polls/{$this->pollId($locked)}/vote", [], $this->headers())->assertUnprocessable();
    }

    public function test_answers_lock_once_someone_voted_but_other_fields_still_change(): void
    {
        [$id, $options, $pollId] = $this->createPoll();
        $this->vote($id, [$options[0]])->assertOk();

        $this->putJson("/api/announcements/{$id}", ['items' => [['type' => 'poll', 'id' => $pollId, 'options' => ['X', 'Y']]]], $this->headers())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.options');

        $this->putJson("/api/announcements/{$id}", ['items' => [['type' => 'poll', 'id' => $pollId, 'question' => 'Which weekday?']]], $this->headers())
            ->assertOk()
            ->assertJsonPath('items.0.question', 'Which weekday?');
    }

    public function test_answers_can_change_before_anyone_votes(): void
    {
        [$id, , $pollId] = $this->createPoll();

        $this->putJson("/api/announcements/{$id}", ['items' => [['type' => 'poll', 'id' => $pollId, 'options' => ['X', 'Y']]]], $this->headers())
            ->assertOk()
            ->assertJsonCount(2, 'items.0.options')
            ->assertJsonPath('items.0.options.0.label', 'X');
    }

    public function test_leaving_the_poll_out_of_items_removes_it(): void
    {
        [$id] = $this->createPoll();

        $this->putJson("/api/announcements/{$id}", ['items' => []], $this->headers())
            ->assertOk()
            ->assertJsonPath('items', []);

        $this->assertSame(0, AnnouncementPoll::count());
    }

    public function test_max_choices_null_makes_it_multiple_choice_without_a_limit(): void
    {
        [$id, $options, $pollId] = $this->createPoll();

        $this->putJson("/api/announcements/{$id}", ['items' => [['type' => 'poll', 'id' => $pollId, 'max_choices' => null]]], $this->headers())
            ->assertOk()
            ->assertJsonPath('items.0.allow_multiple', true)
            ->assertJsonPath('items.0.max_choices', null);

        $this->vote($id, $options)->assertOk();
    }

    public function test_a_min_above_the_default_single_choice_max_is_rejected(): void
    {
        $this->postJson('/api/announcements', [
            'title' => 'A', 'body' => 'B',
            'items' => [$this->p(['options' => ['a', 'b', 'c'], 'min_choices' => 2])],
        ], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('items.0.max_choices');
    }

    public function test_invalid_choice_limits_are_rejected(): void
    {
        $this->postJson('/api/announcements', [
            'title' => 'A', 'body' => 'B',
            'items' => [$this->p(['options' => ['a', 'b'], 'min_choices' => 2, 'max_choices' => 3])],
        ], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('items.0.max_choices');
    }

    public function test_the_option_count_limit_comes_from_config(): void
    {
        config(['services.announcements.poll.max_options' => 2]);

        $this->postJson('/api/announcements', [
            'title' => 'A', 'body' => 'B', 'items' => [$this->p(['options' => ['a', 'b', 'c']])],
        ], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('items.0.options');
    }

    public function test_voter_names_are_shown_only_when_the_poll_allows_it(): void
    {
        [$private, $privateOptions] = $this->createPoll();
        $this->vote($private, [$privateOptions[0]])->assertOk();
        $this->getJson("/api/announcements/{$private}/polls/{$this->pollId($private)}/voters", $this->headers())->assertForbidden();

        [$public, $publicOptions] = $this->createPoll(['show_voters' => true]);
        User::create(['id' => 10, 'name' => 'Ahmad', 'email' => 'a@example.com']);
        AnnouncementPollVote::create(['poll_id' => AnnouncementPoll::where('announcement_id', $public)->value('id'), 'option_id' => $publicOptions[1], 'user_id' => 10]);

        // show_results: names stay hidden until this user has voted too
        $this->getJson("/api/announcements/{$public}/polls/{$this->pollId($public)}/voters", $this->headers())->assertForbidden();

        $this->vote($public, [$publicOptions[0]])->assertOk();
        $this->getJson("/api/announcements/{$public}/polls/{$this->pollId($public)}/voters?option_id={$publicOptions[1]}", $this->headers())
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.name', 'Ahmad');
    }

    public function test_a_post_without_a_poll_has_no_vote_endpoint(): void
    {
        $announcement = Announcement::create(['title' => 'A', 'body' => 'B']);

        $this->vote($announcement->id, [1], 999)->assertNotFound();
    }

    // ── many polls, required, mixed with questions ──────────────────────────

    public function test_many_polls_each_take_their_own_vote(): void
    {
        $response = $this->postJson('/api/announcements', ['title' => 'Lunch', 'body' => 'Vote', 'items' => [
            $this->p(['question' => 'Which day?', 'options' => ['Sun', 'Mon']]),
            $this->p(['question' => 'Which dish?', 'options' => ['Sun', 'Pizza']]), // the same label on another poll is fine
        ]], $this->headers())->assertCreated();
        $id = $response->json('id');

        $this->vote($id, [$response->json('items.0.options.1.id')], $response->json('items.0.id'))->assertOk();
        $this->vote($id, [$response->json('items.1.options.1.id')], $response->json('items.1.id'))->assertOk();
        // An option of the other poll on this poll is refused.
        $this->vote($id, [$response->json('items.0.options.0.id')], $response->json('items.1.id'))->assertUnprocessable();

        $this->getJson("/api/announcements/{$id}", $this->headers())
            ->assertJsonPath('items.0.question', 'Which day?')
            ->assertJsonPath('items.0.my_option_ids', [$response->json('items.0.options.1.id')])
            ->assertJsonPath('items.1.question', 'Which dish?')
            ->assertJsonPath('items.1.my_option_ids', [$response->json('items.1.options.1.id')]);
    }

    public function test_the_same_answer_twice_in_one_poll_is_refused(): void
    {
        $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B', 'items' => [$this->p(['options' => ['Sun', ' sun ']])]], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors(['items.0.options' => 'Each answer must be different.']);
    }

    public function test_a_new_poll_needs_its_question_and_options_even_on_edit(): void
    {
        [$id] = $this->createPoll();

        $this->putJson("/api/announcements/{$id}", ['items' => [['type' => 'poll', 'question' => 'No answers?']]], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('items.0.options');
    }

    public function test_questions_and_polls_share_one_order(): void
    {
        $id = $this->postJson('/api/announcements', ['title' => 'Mixed', 'body' => 'B', 'items' => [
            ['type' => 'question', 'text' => 'Question at the top'],
            $this->p(['question' => 'Poll in the middle']),
            ['type' => 'question', 'text' => 'Question at the end'],
        ]], $this->headers())->assertCreated()->json('id');

        $items = $this->getJson("/api/announcements/{$id}", $this->headers())->json('items');

        $this->assertSame(['question', 'poll', 'question'], array_column($items, 'type'));
        $this->assertSame([0, 1, 2], array_column($items, 'position'));

        // Moving the poll to the top keeps its id and votes.
        [$q1, $poll, $q2] = array_column($items, 'id');
        $this->vote($id, [$items[1]['options'][0]['id']], $poll)->assertOk();

        $items = $this->putJson("/api/announcements/{$id}", ['items' => [
            ['type' => 'poll', 'id' => $poll],
            ['type' => 'question', 'id' => $q2, 'text' => 'Question at the end'],
            ['type' => 'question', 'id' => $q1, 'text' => 'Question at the top'],
        ]], $this->headers())->assertOk()->json('items');

        $this->assertSame([$poll, $q2, $q1], array_column($items, 'id'));
        $this->assertSame(1, $items[0]['total_voters']);
    }

    public function test_a_required_poll_holds_the_popup_until_voted(): void
    {
        [$id, $options] = $this->createPoll();
        $this->postJson('/api/announcements/mark-seen', ['announcement_ids' => [$id]], $this->headers())->assertSuccessful();

        $this->assertSame([$id], $this->unseenIds());

        $this->vote($id, [$options[0]])->assertOk();
        $this->assertSame([], $this->unseenIds());
    }

    public function test_an_optional_or_closed_poll_does_not_hold_the_popup(): void
    {
        [$optional] = $this->createPoll(['required' => false]);
        [$closing] = $this->createPoll(['closes_at' => now()->addHour()->toIso8601String()]);
        $this->postJson('/api/announcements/mark-seen', ['announcement_ids' => [$optional, $closing]], $this->headers())->assertSuccessful();

        $this->assertSame([$closing], $this->unseenIds());
        $this->assertFalse($this->userView($optional)['required']);

        AnnouncementPoll::query()->where('announcement_id', $closing)->update(['closes_at' => now()->subMinute()]);
        $this->assertSame([], $this->unseenIds()); // can't vote any more
    }

    public function test_the_report_has_each_poll(): void
    {
        $response = $this->postJson('/api/announcements', ['title' => 'Lunch', 'body' => 'Vote', 'items' => [
            $this->p(['question' => 'Which day?', 'options' => ['Sun', 'Mon']]),
            $this->p(['question' => 'Which dish?', 'options' => ['Pasta', 'Pizza'], 'required' => false]),
        ]], $this->headers())->assertCreated();
        $id = $response->json('id');
        $this->vote($id, [$response->json('items.1.options.1.id')], $response->json('items.1.id'))->assertOk();

        $this->getJson("/api/announcements/reports/{$id}", $this->headers())->assertOk()
            ->assertJsonPath('items.0.question', 'Which day?')
            ->assertJsonPath('items.0.total_voters', 0)
            ->assertJsonPath('items.1.required', false)
            ->assertJsonPath('items.1.total_voters', 1)
            ->assertJsonPath('items.1.voters.data.0.option_label', 'Pizza')
            ->assertJsonPath('summary.poll_voters', 1);

        $this->getJson("/api/announcements/reports/{$id}?list=voters", $this->headers())->assertOk()->assertJsonPath('meta.total', 0); // the first poll
        $this->getJson("/api/announcements/reports/{$id}?list=voters&poll_id={$response->json('items.1.id')}", $this->headers())->assertOk()->assertJsonPath('meta.total', 1);
    }
}
