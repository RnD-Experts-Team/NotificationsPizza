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
 * The written question on an announcement: always required, answers of
 * 10–2000 characters, one per person (answering again edits it). A post
 * with an unanswered question stays in the popup.
 */
class AnnouncementQuestionTest extends TestCase
{
    use FakesAuthServer, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeAuthServer(); // user 9, Dana
    }

    private function createWithQuestion(array $extra = []): int
    {
        return $this->postJson('/api/announcements', array_merge([
            'title' => 'Weekly',
            'body' => 'Read and answer',
            'question' => ['text' => 'What will you change this week?'],
        ], $extra), $this->headers())->assertCreated()->json('id');
    }

    private function answer(int $id, mixed $answer)
    {
        return $this->putJson("/api/announcements/{$id}/question/answer", ['answer' => $answer], $this->headers());
    }

    private function unseenIds(): array
    {
        return collect($this->getJson('/api/announcements/unseen', $this->headers())->assertOk()->json())->pluck('id')->all();
    }

    public function test_a_post_can_be_created_with_a_question(): void
    {
        $id = $this->createWithQuestion();

        $this->getJson("/api/announcements/{$id}", $this->headers())
            ->assertOk()
            ->assertJsonPath('question.text', 'What will you change this week?')
            ->assertJsonPath('question.required', true) // the default
            ->assertJsonPath('question.my_answer', null)
            ->assertJsonPath('question.answered_at', null);
    }

    public function test_a_post_without_a_question_has_question_null(): void
    {
        $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B'], $this->headers())
            ->assertCreated()
            ->assertJsonPath('question', null);
    }

    public function test_the_question_text_is_validated(): void
    {
        $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B', 'question' => ['text' => 'Hi']], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('question.text');

        $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B', 'question' => []], $this->headers())
            ->assertCreated()->assertJsonPath('question', null); // an empty object = no question

        $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B', 'question' => ['text' => str_repeat('a', 501)]], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('question.text');
    }

    public function test_editing_the_text_keeps_the_answers_and_null_removes_everything(): void
    {
        $id = $this->createWithQuestion();
        $this->answer($id, 'Clean the oven every night')->assertOk();

        $this->putJson("/api/announcements/{$id}", ['question' => ['text' => 'What did you change this week?']], $this->headers())
            ->assertOk()
            ->assertJsonPath('question.text', 'What did you change this week?')
            ->assertJsonPath('question.my_answer', 'Clean the oven every night')
            ->assertJsonPath('question.answers_count', 1);

        $this->putJson("/api/announcements/{$id}", ['question' => null], $this->headers())
            ->assertOk()
            ->assertJsonPath('question', null);

        $this->assertSame(0, AnnouncementQuestion::query()->count());
        $this->assertSame(0, AnnouncementQuestionAnswer::query()->count());
    }

    public function test_an_edit_without_question_leaves_it_alone(): void
    {
        $id = $this->createWithQuestion();

        $this->putJson("/api/announcements/{$id}", ['title' => 'Renamed'], $this->headers())
            ->assertOk()
            ->assertJsonPath('question.text', 'What will you change this week?');
    }

    public function test_a_question_can_be_added_to_an_existing_post(): void
    {
        $id = $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B'], $this->headers())->json('id');

        $this->putJson("/api/announcements/{$id}", ['question' => ['text' => 'Anything to add?']], $this->headers())
            ->assertOk()
            ->assertJsonPath('question.text', 'Anything to add?');
    }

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

    public function test_the_feed_shows_my_answer(): void
    {
        $id = $this->createWithQuestion();
        $this->answer($id, 'My answer is here')->assertOk();

        $post = collect($this->getJson('/api/announcements/visible', $this->headers())->assertOk()->json())->firstWhere('id', $id);

        $this->assertSame('My answer is here', $post['question']['my_answer']);
        $this->assertNotNull($post['question']['answered_at']);
        $this->assertArrayNotHasKey('answers_count', $post['question']); // admin only
    }

    public function test_a_post_without_a_question_cannot_be_answered(): void
    {
        $id = $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B'], $this->headers())->json('id');

        $this->answer($id, 'An answer for nothing')->assertNotFound();
    }

    public function test_only_live_posts_can_be_answered(): void
    {
        $scheduled = $this->createWithQuestion(['starts_at' => now()->addDay()->toIso8601String()]);
        $off = $this->createWithQuestion(['is_active' => false]);
        $ended = $this->createWithQuestion(['starts_at' => now()->subDays(3)->toIso8601String(), 'ends_at' => now()->subDay()->toIso8601String()]);

        foreach ([$scheduled, $off, $ended] as $id) {
            $this->answer($id, 'Too early or too late')->assertNotFound();
        }

        $this->assertSame(0, AnnouncementQuestionAnswer::query()->count());
    }

    public function test_a_post_that_is_not_for_me_cannot_be_answered(): void
    {
        User::create(['id' => 10, 'name' => 'Ahmad', 'email' => 'ahmad@example.com']);
        $post = Announcement::create(['title' => 'Private', 'body' => 'B', 'targeted' => true]);
        $post->question()->create(['text' => 'Only for Ahmad']);
        $post->recipients()->create(['user_id' => 10, 'version' => 1]);

        $this->answer($post->id, 'I should not be here')->assertNotFound();
    }

    public function test_the_popup_keeps_a_seen_post_until_its_question_is_answered(): void
    {
        $withQuestion = $this->createWithQuestion();
        $plain = $this->postJson('/api/announcements', ['title' => 'Plain', 'body' => 'B'], $this->headers())->json('id');

        $this->postJson('/api/announcements/mark-seen', ['announcement_ids' => [$withQuestion, $plain]], $this->headers())->assertSuccessful();

        $this->assertSame([$withQuestion], $this->unseenIds());

        $this->answer($withQuestion, 'Done, answered it')->assertOk();

        $this->assertSame([], $this->unseenIds());
    }

    public function test_an_answered_but_unseen_post_still_shows_in_the_popup(): void
    {
        $id = $this->createWithQuestion();
        $this->answer($id, 'Answered from the feed')->assertOk();

        $this->assertSame([$id], $this->unseenIds()); // not seen yet: popup rule unchanged
    }

    public function test_a_post_can_have_a_poll_and_a_question(): void
    {
        $response = $this->postJson('/api/announcements', [
            'title' => 'Both', 'body' => 'B',
            'poll' => ['question' => 'Which day?', 'options' => ['Sun', 'Mon']],
            'question' => ['text' => 'Why that day?'],
        ], $this->headers())->assertCreated();

        $id = $response->json('id');
        $this->putJson("/api/announcements/{$id}/poll/vote", ['option_ids' => [$response->json('poll.options.0.id')]], $this->headers())->assertOk();
        $this->answer($id, 'Because Sunday is quiet')->assertOk();

        $this->getJson("/api/announcements/{$id}", $this->headers())
            ->assertJsonPath('poll.my_option_ids.0', $response->json('poll.options.0.id'))
            ->assertJsonPath('question.my_answer', 'Because Sunday is quiet');
    }

    public function test_the_admin_list_has_the_answers_count(): void
    {
        $id = $this->createWithQuestion();
        $this->answer($id, 'An answer to count')->assertOk();

        $this->getJson('/api/announcements', $this->headers())
            ->assertOk()
            ->assertJsonPath('data.0.question.answers_count', 1);
    }

    public function test_the_report_lists_answers_and_who_did_not_answer(): void
    {
        User::create(['id' => 10, 'name' => 'Ahmad', 'email' => 'ahmad@example.com']);
        User::create(['id' => 11, 'name' => 'Sara', 'email' => 'sara@example.com']);
        $id = $this->createWithQuestion();
        $this->answer($id, 'Dana answers this')->assertOk();
        AnnouncementQuestionAnswer::create(['question_id' => AnnouncementQuestion::query()->value('id'), 'user_id' => 10, 'answer' => 'Ahmad answers this']);

        $report = $this->getJson("/api/announcements/reports/{$id}", $this->headers())->assertOk();

        $report->assertJsonPath('question.text', 'What will you change this week?')
            ->assertJsonPath('question.audience_count', 3)
            ->assertJsonPath('question.answers_count', 2)
            ->assertJsonPath('question.not_answered_count', 1)
            ->assertJsonPath('question.not_answered.data.0.name', 'Sara')
            ->assertJsonPath('summary.question_answers', 2);
        $this->assertEqualsCanonicalizing(['Dana answers this', 'Ahmad answers this'], collect($report->json('question.answers.data'))->pluck('answer')->all());

        $this->getJson("/api/announcements/reports/{$id}?list=answers", $this->headers())
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $this->getJson('/api/announcements/reports/overview', $this->headers())
            ->assertOk()
            ->assertJsonPath('engagement.question_answers', 2);
    }

    public function test_the_report_csv_of_answers(): void
    {
        $id = $this->createWithQuestion();
        $this->answer($id, 'Answer, with a comma')->assertOk();

        $csv = $this->get("/api/announcements/reports/{$id}?list=answers&format=csv", $this->headers())->assertOk()->streamedContent();

        $this->assertStringStartsWith("id,name,email,answer,answered_at\n", $csv);
        $this->assertStringContainsString('"Answer, with a comma"', $csv);
    }

    public function test_question_lists_on_a_post_without_a_question_are_404(): void
    {
        $id = $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B'], $this->headers())->json('id');

        $this->getJson("/api/announcements/reports/{$id}", $this->headers())->assertOk()->assertJsonPath('question', null);
        $this->getJson("/api/announcements/reports/{$id}?list=not_answered", $this->headers())
            ->assertNotFound()
            ->assertJsonPath('message', 'This announcement has no question.');
    }

    public function test_an_optional_question_can_be_answered_but_does_not_hold_the_popup(): void
    {
        $id = $this->createWithQuestion(['question' => ['text' => 'Any ideas for the menu?', 'required' => false]]);

        $this->getJson("/api/announcements/{$id}", $this->headers())->assertJsonPath('question.required', false);

        $this->postJson('/api/announcements/mark-seen', ['announcement_ids' => [$id]], $this->headers())->assertSuccessful();
        $this->assertSame([], $this->unseenIds()); // seen: gone, though not answered

        // Still 10+ characters when someone does answer.
        $this->answer($id, 'too short')->assertUnprocessable()->assertJsonValidationErrors('answer');
        $this->answer($id, 'More pizza options')->assertOk()->assertJsonPath('required', false);
    }

    public function test_required_can_be_switched_on_edit_and_is_kept_when_not_sent(): void
    {
        $id = $this->createWithQuestion();
        $this->postJson('/api/announcements/mark-seen', ['announcement_ids' => [$id]], $this->headers())->assertSuccessful();
        $this->assertSame([$id], $this->unseenIds()); // required, not answered

        $this->putJson("/api/announcements/{$id}", ['question' => ['text' => 'What will you change this week?', 'required' => false]], $this->headers())
            ->assertOk()->assertJsonPath('question.required', false);
        $this->assertSame([], $this->unseenIds());

        // Changing only the text keeps it optional.
        $this->putJson("/api/announcements/{$id}", ['question' => ['text' => 'New wording here']], $this->headers())
            ->assertOk()->assertJsonPath('question.required', false);

        $this->putJson("/api/announcements/{$id}", ['question' => ['text' => 'New wording here', 'required' => true]], $this->headers())
            ->assertOk()->assertJsonPath('question.required', true);
        $this->assertSame([$id], $this->unseenIds());
    }

    public function test_required_must_be_a_boolean(): void
    {
        $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B', 'question' => ['text' => 'Hello there', 'required' => 'maybe']], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('question.required');
    }

    public function test_the_report_says_whether_the_question_is_required(): void
    {
        $id = $this->createWithQuestion(['question' => ['text' => 'Optional one here', 'required' => false]]);

        $this->getJson("/api/announcements/reports/{$id}", $this->headers())
            ->assertOk()
            ->assertJsonPath('question.required', false);
    }

    public function test_deleting_the_post_deletes_its_question_and_answers(): void
    {
        $id = $this->createWithQuestion();
        $this->answer($id, 'Soon to be gone')->assertOk();

        $this->deleteJson("/api/announcements/{$id}", [], $this->headers())->assertSuccessful();

        $this->assertSame(0, AnnouncementQuestion::query()->count());
        $this->assertSame(0, AnnouncementQuestionAnswer::query()->count());
    }
}

