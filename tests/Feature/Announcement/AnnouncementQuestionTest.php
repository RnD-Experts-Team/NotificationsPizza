<?php

namespace Tests\Feature\Announcement;

use App\Models\Announcement;
use App\Models\AnnouncementQuestion;
use App\Models\AnnouncementQuestionAnswer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * Written questions on an announcement, sent in `items` (one ordered list
 * with the polls): answers of 10–2000 characters, one per person and question
 * (answering again edits it). A required unanswered question holds the post
 * in the popup. show_answers / show_names decide who reads the others' answers.
 */
class AnnouncementQuestionTest extends TestCase
{
    use FakesAuthServer, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeAuthServer(); // user 9, Dana
    }

    private function q(string $text, array $extra = []): array
    {
        return ['type' => 'question', 'text' => $text] + $extra;
    }

    private function createWith(array $items, array $extra = []): int
    {
        return $this->postJson('/api/announcements', array_merge([
            'title' => 'Weekly',
            'body' => 'Read and answer',
            'items' => $items,
        ], $extra), $this->headers())->assertCreated()->json('id');
    }

    private function createWithQuestion(array $question = [], array $extra = []): int
    {
        return $this->createWith([$this->q('What will you change this week?', $question)], $extra);
    }

    /** The post's question at $index (in its order). */
    private function questionId(int $postId, int $index = 0): int
    {
        return (int) AnnouncementQuestion::query()->where('announcement_id', $postId)->orderBy('position')->orderBy('id')->skip($index)->value('id');
    }

    private function answer(int $postId, mixed $answer, ?int $questionId = null)
    {
        $questionId ??= $this->questionId($postId);

        return $this->putJson("/api/announcements/{$postId}/questions/{$questionId}/answer", ['answer' => $answer], $this->headers());
    }

    private function othersAnswers(int $postId, ?int $questionId = null)
    {
        $questionId ??= $this->questionId($postId);

        return $this->getJson("/api/announcements/{$postId}/questions/{$questionId}/answers", $this->headers());
    }

    private function unseenIds(): array
    {
        return collect($this->getJson('/api/announcements/unseen', $this->headers())->assertOk()->json())->pluck('id')->all();
    }

    private function markSeen(int ...$ids): void
    {
        $this->postJson('/api/announcements/mark-seen', ['announcement_ids' => $ids], $this->headers())->assertSuccessful();
    }

    // ── create / edit ───────────────────────────────────────────────────────

    public function test_a_post_can_be_created_with_a_question(): void
    {
        $id = $this->createWithQuestion();

        $this->getJson("/api/announcements/{$id}", $this->headers())
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.type', 'question')
            ->assertJsonPath('items.0.position', 0)
            ->assertJsonPath('items.0.text', 'What will you change this week?')
            ->assertJsonPath('items.0.required', true) // the defaults
            ->assertJsonPath('items.0.show_answers', 'never')
            ->assertJsonPath('items.0.show_names', false)
            ->assertJsonPath('items.0.can_see_answers', false)
            ->assertJsonPath('items.0.my_answer', null)
            ->assertJsonPath('items.0.answered_at', null);
    }

    public function test_a_post_without_items_has_an_empty_list(): void
    {
        $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B'], $this->headers())
            ->assertCreated()
            ->assertJsonPath('items', []);

        $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B', 'items' => []], $this->headers())
            ->assertCreated()
            ->assertJsonPath('items', []);
    }

    public function test_many_questions_keep_the_order_they_were_sent_in(): void
    {
        $id = $this->createWith([
            $this->q('First question here'),
            $this->q('Second question here', ['required' => false]),
            $this->q('Third question here', ['show_answers' => 'always']),
        ]);

        $items = $this->getJson("/api/announcements/{$id}", $this->headers())->assertOk()->json('items');

        $this->assertSame(['First question here', 'Second question here', 'Third question here'], array_column($items, 'text'));
        $this->assertSame([0, 1, 2], array_column($items, 'position'));
        $this->assertSame([true, false, true], array_column($items, 'required'));
        $this->assertSame(['never', 'never', 'always'], array_column($items, 'show_answers'));
    }

    public function test_the_items_are_validated(): void
    {
        $post = fn (array $body) => $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B'] + $body, $this->headers());

        $post(['items' => [$this->q('Hi')]])->assertUnprocessable()->assertJsonValidationErrors('items.0.text');
        $post(['items' => [$this->q(str_repeat('a', 501))]])->assertUnprocessable()->assertJsonValidationErrors('items.0.text');
        $post(['items' => [['type' => 'question']]])->assertUnprocessable()->assertJsonValidationErrors('items.0.text');
        $post(['items' => [['type' => 'video', 'text' => 'Hello there']]])->assertUnprocessable()->assertJsonValidationErrors('items.0.type');
        $post(['items' => [$this->q('Hello there', ['required' => 'maybe'])]])->assertUnprocessable()->assertJsonValidationErrors('items.0.required');
        $post(['items' => [$this->q('Hello there', ['show_answers' => 'sometimes'])]])->assertUnprocessable()->assertJsonValidationErrors('items.0.show_answers');
        $post(['items' => [$this->q('Hello there', ['show_names' => 'yes please'])]])->assertUnprocessable()->assertJsonValidationErrors('items.0.show_names');
        $post(['items' => [$this->q('Hello there', ['id' => 5])]])->assertUnprocessable()->assertJsonValidationErrors('items.0.id'); // no ids on create
    }

    public function test_the_old_question_and_poll_keys_are_refused(): void
    {
        $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B', 'question' => ['text' => 'Old shape here']], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('question');

        $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B', 'poll' => ['question' => 'Old?', 'options' => ['a', 'b']]], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('poll');
    }

    public function test_the_number_of_items_is_limited_by_config(): void
    {
        config(['services.announcements.max_items' => 2]);

        $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B', 'items' => [
            $this->q('Question one'), $this->q('Question two'), $this->q('Question three'),
        ]], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('items');

        $this->createWith([$this->q('Question one'), $this->q('Question two')]);
    }

    public function test_an_edit_with_ids_keeps_answers_reorders_adds_and_removes(): void
    {
        $id = $this->createWith([$this->q('Keep me please'), $this->q('Remove me please')]);
        [$keep, $remove] = [$this->questionId($id, 0), $this->questionId($id, 1)];
        $this->answer($id, 'Answer that must stay', $keep)->assertOk();
        $this->answer($id, 'Answer that will go away', $remove)->assertOk();

        $items = $this->putJson("/api/announcements/{$id}", ['items' => [
            $this->q('A brand new question'),
            $this->q('Keep me, reworded', ['id' => $keep]),
        ]], $this->headers())->assertOk()->json('items');

        $this->assertSame(['A brand new question', 'Keep me, reworded'], array_column($items, 'text'));
        $this->assertSame($keep, $items[1]['id']);
        $this->assertSame('Answer that must stay', $items[1]['my_answer']);
        $this->assertSame(1, $items[1]['answers_count']); // admin view
        $this->assertNull(AnnouncementQuestion::find($remove));
        $this->assertSame(['Answer that must stay'], AnnouncementQuestionAnswer::query()->pluck('answer')->all());
    }

    public function test_an_id_from_another_post_or_listed_twice_is_refused(): void
    {
        $mine = $this->createWithQuestion();
        $other = $this->createWithQuestion();

        $this->putJson("/api/announcements/{$mine}", ['items' => [$this->q('Stolen question', ['id' => $this->questionId($other)])]], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors(['items.0.id' => "This question isn't on this announcement."]);

        $qid = $this->questionId($mine);
        $this->putJson("/api/announcements/{$mine}", ['items' => [$this->q('Same one', ['id' => $qid]), $this->q('Same one again', ['id' => $qid])]], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('items.1.id');

        $this->assertSame('What will you change this week?', AnnouncementQuestion::find($qid)->text); // nothing saved
    }

    public function test_null_or_an_empty_list_removes_everything_and_no_items_key_leaves_them(): void
    {
        $id = $this->createWithQuestion();
        $this->answer($id, 'Clean the oven every night')->assertOk();

        $this->putJson("/api/announcements/{$id}", ['title' => 'Renamed'], $this->headers())
            ->assertOk()->assertJsonPath('items.0.text', 'What will you change this week?');

        $this->putJson("/api/announcements/{$id}", ['items' => null], $this->headers())
            ->assertOk()->assertJsonPath('items', []);

        $this->assertSame(0, AnnouncementQuestion::query()->count());
        $this->assertSame(0, AnnouncementQuestionAnswer::query()->count());
    }

    public function test_questions_can_be_added_to_an_existing_post(): void
    {
        $id = $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B'], $this->headers())->json('id');

        $this->putJson("/api/announcements/{$id}", ['items' => [$this->q('Anything to add?')]], $this->headers())
            ->assertOk()
            ->assertJsonPath('items.0.text', 'Anything to add?');
    }

    public function test_settings_change_on_edit_and_are_kept_when_not_sent(): void
    {
        $id = $this->createWithQuestion(['required' => false, 'show_answers' => 'always', 'show_names' => true]);
        $qid = $this->questionId($id);

        $this->putJson("/api/announcements/{$id}", ['items' => [$this->q('New wording here', ['id' => $qid])]], $this->headers())
            ->assertOk()
            ->assertJsonPath('items.0.required', false)
            ->assertJsonPath('items.0.show_answers', 'always')
            ->assertJsonPath('items.0.show_names', true);

        $this->putJson("/api/announcements/{$id}", ['items' => [$this->q('New wording here', ['id' => $qid, 'required' => true, 'show_answers' => 'after_answer'])]], $this->headers())
            ->assertOk()
            ->assertJsonPath('items.0.required', true)
            ->assertJsonPath('items.0.show_answers', 'after_answer');
    }

    // ── answering ───────────────────────────────────────────────────────────

    public function test_the_answer_must_be_at_least_10_characters_after_trimming(): void
    {
        $id = $this->createWithQuestion();

        $this->answer($id, '123456789')->assertUnprocessable()
            ->assertJsonValidationErrors(['answer' => 'The answer must be at least 10 characters.']);
        $this->answer($id, '     ok         ')->assertUnprocessable()->assertJsonValidationErrors('answer');
        $this->answer($id, '')->assertUnprocessable()->assertJsonValidationErrors('answer');
        $this->answer($id, null)->assertUnprocessable()->assertJsonValidationErrors('answer');
        $this->answer($id, ['not', 'text'])->assertUnprocessable()->assertJsonValidationErrors('answer');
        $this->answer($id, str_repeat('a', 2001))->assertUnprocessable()->assertJsonValidationErrors('answer');

        $this->answer($id, '  1234567890  ')
            ->assertOk()
            ->assertJsonPath('my_answer', '1234567890');
    }

    public function test_answering_again_edits_the_one_answer(): void
    {
        $id = $this->createWithQuestion();

        $this->answer($id, 'First answer here')->assertOk();
        $this->answer($id, 'Second, better answer')->assertOk()->assertJsonPath('my_answer', 'Second, better answer');

        $this->assertSame(1, AnnouncementQuestionAnswer::query()->count());
        $this->assertSame('Second, better answer', AnnouncementQuestionAnswer::query()->value('answer'));
    }

    public function test_each_question_has_its_own_answer(): void
    {
        $id = $this->createWith([$this->q('First question here'), $this->q('Second question here')]);

        $this->answer($id, 'Answer to the first', $this->questionId($id, 0))->assertOk();
        $this->answer($id, 'Answer to the second', $this->questionId($id, 1))->assertOk();

        $this->getJson("/api/announcements/{$id}", $this->headers())
            ->assertJsonPath('items.0.my_answer', 'Answer to the first')
            ->assertJsonPath('items.1.my_answer', 'Answer to the second');
    }

    public function test_the_feed_shows_my_answer(): void
    {
        $id = $this->createWithQuestion();
        $this->answer($id, 'My answer is here')->assertOk();

        $post = collect($this->getJson('/api/announcements/visible', $this->headers())->assertOk()->json())->firstWhere('id', $id);

        $this->assertSame('My answer is here', $post['items'][0]['my_answer']);
        $this->assertNotNull($post['items'][0]['answered_at']);
        $this->assertArrayNotHasKey('answers_count', $post['items'][0]); // admin only, unless the answers are shared
    }

    public function test_a_question_of_another_post_or_unknown_is_404(): void
    {
        $plain = $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B'], $this->headers())->json('id');
        $other = $this->createWithQuestion();

        $this->answer($plain, 'An answer for nothing', $this->questionId($other))->assertNotFound();
        $this->answer($plain, 'An answer for nothing', 999)->assertNotFound();
        $this->assertSame(0, AnnouncementQuestionAnswer::query()->count());
    }

    public function test_only_live_posts_can_be_answered(): void
    {
        $scheduled = $this->createWithQuestion([], ['starts_at' => now()->addDay()->toIso8601String()]);
        $off = $this->createWithQuestion([], ['is_active' => false]);
        $ended = $this->createWithQuestion([], ['starts_at' => now()->subDays(3)->toIso8601String(), 'ends_at' => now()->subDay()->toIso8601String()]);

        foreach ([$scheduled, $off, $ended] as $id) {
            $this->answer($id, 'Too early or too late')->assertNotFound();
        }

        $this->assertSame(0, AnnouncementQuestionAnswer::query()->count());
    }

    public function test_a_post_that_is_not_for_me_cannot_be_answered_or_read(): void
    {
        User::create(['id' => 10, 'name' => 'Ahmad', 'email' => 'ahmad@example.com']);
        $post = Announcement::create(['title' => 'Private', 'body' => 'B', 'targeted' => true]);
        $question = $post->questions()->create(['text' => 'Only for Ahmad', 'show_answers' => 'always']);
        $post->recipients()->create(['user_id' => 10, 'version' => 1]);

        $this->answer($post->id, 'I should not be here', $question->id)->assertNotFound();
        $this->othersAnswers($post->id, $question->id)->assertNotFound();
    }

    // ── the popup ───────────────────────────────────────────────────────────

    public function test_the_popup_keeps_a_seen_post_until_its_question_is_answered(): void
    {
        $withQuestion = $this->createWithQuestion();
        $plain = $this->postJson('/api/announcements', ['title' => 'Plain', 'body' => 'B'], $this->headers())->json('id');

        $this->markSeen($withQuestion, $plain);

        $this->assertSame([$withQuestion], $this->unseenIds());

        $this->answer($withQuestion, 'Done, answered it')->assertOk();

        $this->assertSame([], $this->unseenIds());
    }

    public function test_the_popup_waits_for_every_required_question_but_not_the_optional_ones(): void
    {
        $id = $this->createWith([
            $this->q('Required number one'),
            $this->q('Optional question here', ['required' => false]),
            $this->q('Required number two'),
        ]);
        $this->markSeen($id);

        $this->answer($id, 'First one is answered', $this->questionId($id, 0))->assertOk();
        $this->assertSame([$id], $this->unseenIds()); // the second required one is left

        $this->answer($id, 'Second one is answered', $this->questionId($id, 2))->assertOk();
        $this->assertSame([], $this->unseenIds()); // the optional one doesn't hold it
    }

    public function test_an_answered_but_unseen_post_still_shows_in_the_popup(): void
    {
        $id = $this->createWithQuestion();
        $this->answer($id, 'Answered from the feed')->assertOk();

        $this->assertSame([$id], $this->unseenIds()); // not seen yet: popup rule unchanged
    }

    public function test_an_optional_question_can_be_answered_but_does_not_hold_the_popup(): void
    {
        $id = $this->createWithQuestion(['required' => false]);

        $this->getJson("/api/announcements/{$id}", $this->headers())->assertJsonPath('items.0.required', false);

        $this->markSeen($id);
        $this->assertSame([], $this->unseenIds()); // seen: gone, though not answered

        // Still 10+ characters when someone does answer.
        $this->answer($id, 'too short')->assertUnprocessable()->assertJsonValidationErrors('answer');
        $this->answer($id, 'More pizza options')->assertOk()->assertJsonPath('required', false);
    }

    public function test_switching_required_off_on_edit_releases_the_popup(): void
    {
        $id = $this->createWithQuestion();
        $qid = $this->questionId($id);
        $this->markSeen($id);
        $this->assertSame([$id], $this->unseenIds());

        $this->putJson("/api/announcements/{$id}", ['items' => [$this->q('What will you change this week?', ['id' => $qid, 'required' => false])]], $this->headers())->assertOk();
        $this->assertSame([], $this->unseenIds());

        $this->putJson("/api/announcements/{$id}", ['items' => [$this->q('What will you change this week?', ['id' => $qid, 'required' => true])]], $this->headers())->assertOk();
        $this->assertSame([$id], $this->unseenIds());
    }

    // ── reading the others' answers ─────────────────────────────────────────

    private function withAhmadsAnswer(array $question): array
    {
        User::create(['id' => 10, 'name' => 'Ahmad', 'email' => 'ahmad@example.com']);
        $id = $this->createWithQuestion($question);
        $qid = $this->questionId($id);
        AnnouncementQuestionAnswer::create(['question_id' => $qid, 'user_id' => 10, 'answer' => 'Ahmad wrote this one']);

        return [$id, $qid];
    }

    public function test_never_keeps_the_answers_private(): void
    {
        [$id] = $this->withAhmadsAnswer([]); // default: never
        $this->answer($id, 'Dana wrote this one')->assertOk();

        $this->othersAnswers($id)->assertForbidden()->assertJsonPath('message', 'The answers to this question are not shared.');
        $this->getJson("/api/announcements/{$id}", $this->headers())->assertJsonPath('items.0.can_see_answers', false);
    }

    public function test_after_answer_shows_them_once_you_answered(): void
    {
        [$id] = $this->withAhmadsAnswer(['show_answers' => 'after_answer']);

        $this->othersAnswers($id)->assertForbidden()->assertJsonPath('message', 'Answer the question to see the other answers.');
        $this->getJson("/api/announcements/{$id}", $this->headers())->assertJsonPath('items.0.can_see_answers', false);

        $this->answer($id, 'Dana wrote this one')->assertOk()->assertJsonPath('can_see_answers', true)->assertJsonPath('answers_count', 2);

        $this->othersAnswers($id)->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonCount(2, 'data');
    }

    public function test_always_shows_them_before_answering_and_anonymous_by_default(): void
    {
        [$id] = $this->withAhmadsAnswer(['show_answers' => 'always']);

        $post = collect($this->getJson('/api/announcements/visible', $this->headers())->json())->firstWhere('id', $id);
        $this->assertTrue($post['items'][0]['can_see_answers']);
        $this->assertSame(1, $post['items'][0]['answers_count']);

        $this->othersAnswers($id)->assertOk()
            ->assertJsonPath('data.0.answer', 'Ahmad wrote this one')
            ->assertJsonPath('data.0.user', null); // show_names off
    }

    public function test_show_names_adds_who_wrote_each_answer(): void
    {
        [$id] = $this->withAhmadsAnswer(['show_answers' => 'always', 'show_names' => true]);

        $this->othersAnswers($id)->assertOk()
            ->assertJsonPath('data.0.user', ['id' => 10, 'name' => 'Ahmad']);
    }

    public function test_the_answers_list_is_paged(): void
    {
        [$id, $qid] = $this->withAhmadsAnswer(['show_answers' => 'always']);
        $this->answer($id, 'Dana wrote this one')->assertOk();

        $this->getJson("/api/announcements/{$id}/questions/{$qid}/answers?per_page=1&page=2", $this->headers())->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonCount(1, 'data');
    }

    // ── admin views ─────────────────────────────────────────────────────────

    public function test_the_admin_list_has_the_answers_count(): void
    {
        $id = $this->createWithQuestion();
        $this->answer($id, 'An answer to count')->assertOk();

        $this->getJson('/api/announcements', $this->headers())
            ->assertOk()
            ->assertJsonPath('data.0.items.0.answers_count', 1);
    }

    public function test_the_report_has_each_question_with_its_answers(): void
    {
        User::create(['id' => 10, 'name' => 'Ahmad', 'email' => 'ahmad@example.com']);
        User::create(['id' => 11, 'name' => 'Sara', 'email' => 'sara@example.com']);
        $id = $this->createWith([$this->q('What will you change this week?'), $this->q('Anything else to say?', ['required' => false, 'show_answers' => 'always'])]);
        [$first, $second] = [$this->questionId($id, 0), $this->questionId($id, 1)];
        $this->answer($id, 'Dana answers this', $first)->assertOk();
        AnnouncementQuestionAnswer::create(['question_id' => $first, 'user_id' => 10, 'answer' => 'Ahmad answers this']);
        $this->answer($id, 'Dana on the second', $second)->assertOk();

        $report = $this->getJson("/api/announcements/reports/{$id}", $this->headers())->assertOk();

        $report->assertJsonCount(2, 'items')
            ->assertJsonPath('items.0.type', 'question')
            ->assertJsonPath('items.0.text', 'What will you change this week?')
            ->assertJsonPath('items.0.required', true)
            ->assertJsonPath('items.0.audience_count', 3)
            ->assertJsonPath('items.0.answers_count', 2)
            ->assertJsonPath('items.0.not_answered_count', 1)
            ->assertJsonPath('items.0.not_answered.data.0.name', 'Sara')
            ->assertJsonPath('items.1.required', false)
            ->assertJsonPath('items.1.show_answers', 'always')
            ->assertJsonPath('items.1.answers_count', 1)
            ->assertJsonPath('summary.question_answers', 3);
        $this->assertEqualsCanonicalizing(['Dana answers this', 'Ahmad answers this'], collect($report->json('items.0.answers.data'))->pluck('answer')->all());

        // One list: the first question by default, or ?question_id=.
        $this->getJson("/api/announcements/reports/{$id}?list=answers", $this->headers())->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson("/api/announcements/reports/{$id}?list=answers&question_id={$second}", $this->headers())->assertOk()->assertJsonPath('meta.total', 1);

        $this->getJson('/api/announcements/reports/overview', $this->headers())
            ->assertOk()
            ->assertJsonPath('engagement.question_answers', 3);
    }

    public function test_the_report_csv_of_answers(): void
    {
        $id = $this->createWithQuestion();
        $this->answer($id, 'Answer, with a comma')->assertOk();

        $csv = $this->get("/api/announcements/reports/{$id}?list=answers&format=csv&question_id={$this->questionId($id)}", $this->headers())->assertOk()->streamedContent();

        $this->assertStringStartsWith("id,name,email,answer,answered_at\n", $csv);
        $this->assertStringContainsString('"Answer, with a comma"', $csv);
    }

    public function test_question_lists_without_that_question_are_404(): void
    {
        $id = $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B'], $this->headers())->json('id');
        $other = $this->createWithQuestion();

        $this->getJson("/api/announcements/reports/{$id}", $this->headers())->assertOk()->assertJsonPath('items', []);
        $this->getJson("/api/announcements/reports/{$id}?list=not_answered", $this->headers())
            ->assertNotFound()
            ->assertJsonPath('message', 'This announcement has no question.');
        $this->getJson("/api/announcements/reports/{$id}?list=answers&question_id={$this->questionId($other)}", $this->headers())->assertNotFound();
    }

    public function test_deleting_the_post_deletes_its_questions_and_answers(): void
    {
        $id = $this->createWith([$this->q('First question here'), $this->q('Second question here')]);
        $this->answer($id, 'Soon to be gone')->assertOk();

        $this->deleteJson("/api/announcements/{$id}", [], $this->headers())->assertSuccessful();

        $this->assertSame(0, AnnouncementQuestion::query()->count());
        $this->assertSame(0, AnnouncementQuestionAnswer::query()->count());
    }
}
