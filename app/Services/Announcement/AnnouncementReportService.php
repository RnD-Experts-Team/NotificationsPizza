<?php

namespace App\Services\Announcement;

use App\Models\Announcement;
use App\Models\AnnouncementComment;
use App\Models\AnnouncementLike;
use App\Models\AnnouncementMention;
use App\Models\AnnouncementPoll;
use App\Models\AnnouncementPollVote;
use App\Models\AnnouncementQuestion;
use App\Models\AnnouncementQuestionAnswer;
use App\Models\AnnouncementUserState;
use App\Models\User;
use App\Services\RoleStoreRecipientResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Admin reports. Read-only queries over existing tables; at this size
 * (hundreds of users) plain aggregates are enough — no reporting tables.
 *
 * Filters (all optional): from / to (date range on the event — seen, liked,
 * commented, voted), store_id (only users of that store, via
 * user_store_roles). List methods return query builders so the same query
 * is paged as JSON or streamed as CSV.
 */
class AnnouncementReportService
{
    public function __construct(
        private readonly RoleStoreRecipientResolver $recipients,
    ) {
    }

    public function overview(array $filters): array
    {
        $now = now();
        $posts = Announcement::query()
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->where('created_at', '<=', Carbon::parse($to)->endOfDay()));

        $votes = $this->scoped(AnnouncementPollVote::query(), $filters, 'created_at')->select('poll_id', 'user_id')->distinct();
        $answers = $this->scoped(AnnouncementQuestionAnswer::query(), $filters, 'updated_at');

        return [
            'announcements' => [
                'total' => (clone $posts)->count(),
                'live' => (clone $posts)->where('is_active', true)
                    ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
                    ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $now))
                    ->count(),
                'scheduled' => (clone $posts)->where('is_active', true)->where('starts_at', '>', $now)->count(),
                'ended' => (clone $posts)->where('ends_at', '<', $now)->count(),
                'inactive' => (clone $posts)->where('is_active', false)->count(),
            ],
            'engagement' => [
                'views' => $this->scoped(AnnouncementUserState::query()->whereNotNull('seen_at'), $filters, 'seen_at')->count(),
                'likes' => $this->scoped(AnnouncementLike::query()->where('likeable_type', (new Announcement())->getMorphClass()), $filters, 'created_at')->count(),
                'comments' => $this->scoped(AnnouncementComment::query(), $filters, 'created_at')->count(),
                'poll_voters' => DB::query()->fromSub($votes, 'v')->count(),
                'question_answers' => $answers->count(),
                'mentions' => $this->scoped(AnnouncementMention::query(), $filters, 'created_at')->count(),
            ],
            'top_announcements' => Announcement::query()
                ->select(['id', 'title', 'created_at'])
                ->withCount([
                    'userStates as views_count' => fn ($q) => $this->scoped($q->whereNotNull('seen_at'), $filters, 'seen_at'),
                    'likes' => fn ($q) => $this->scoped($q, $filters, 'created_at'),
                    'comments' => fn ($q) => $this->scoped($q, $filters, 'created_at'),
                ])
                ->orderByRaw('(views_count + likes_count + comments_count) desc')
                ->orderByDesc('id')
                ->limit(5)
                ->get()
                ->makeHidden('media_url'),
        ];
    }

    /**
     * The lists one report holds. `voters` / `not_voted` are per poll
     * (?poll_id=), `answers` / `not_answered` per question (?question_id=);
     * without the id, the post's first one.
     */
    public const LISTS = ['viewers', 'unseen', 'snoozed', 'likers', 'comments', 'voters', 'not_voted', 'answers', 'not_answered'];

    /**
     * Everything about one announcement, each list on page 1. The next pages
     * of one list come from listQuery() (?list=...&page=...).
     */
    public function full(Announcement $announcement, array $filters, int $perPage): array
    {
        $page = fn (string $list, array $ids = []) => self::paginated($this->listQuery($announcement, $list, $filters, null, $ids), $perPage, 1);

        $items = collect()
            ->concat($announcement->questions->map(fn (AnnouncementQuestion $question) => ['type' => 'question'] + $this->questionResults($announcement, $question, $filters) + [
                'answers' => $page('answers', ['question_id' => $question->id]),
                'not_answered' => $page('not_answered', ['question_id' => $question->id]),
            ]))
            ->concat($announcement->polls->map(fn (AnnouncementPoll $poll) => ['type' => 'poll'] + $this->pollResults($announcement, $poll, $filters) + [
                'voters' => $page('voters', ['poll_id' => $poll->id]),
                'not_voted' => $page('not_voted', ['poll_id' => $poll->id]),
            ]))
            ->sortBy([['position', 'asc'], ['type', 'desc'], ['id', 'asc']])
            ->values()
            ->all();

        return [
            'announcement' => $announcement->only(['id', 'title', 'is_active', 'starts_at', 'ends_at', 'created_at', 'created_by'])
                + ['author' => $announcement->author?->only(['id', 'name'])],
            'summary' => $this->summary($announcement, $filters),
            'viewers' => $page('viewers'),
            'unseen' => $page('unseen'),
            'snoozed' => $page('snoozed'),
            'likers' => $page('likers'),
            'comments' => ['top_commenters' => $this->topCommenters($announcement, $filters)] + $page('comments'),
            'items' => $items,
        ];
    }

    /**
     * One list's query, by name (see LISTS). Null for a poll / question list
     * when the post has no such poll / question. $ids: poll_id / question_id.
     */
    public function listQuery(Announcement $announcement, string $list, array $filters, ?int $optionId = null, array $ids = [])
    {
        if (in_array($list, ['voters', 'not_voted'], true)) {
            $poll = $this->pick($announcement->polls(), $ids['poll_id'] ?? null);

            return $poll === null ? null : $this->pollVoters($announcement, $poll, $list === 'not_voted' ? 'not_voted' : null, $optionId, $filters);
        }

        if (in_array($list, ['answers', 'not_answered'], true)) {
            $question = $this->pick($announcement->questions(), $ids['question_id'] ?? null);

            return $question === null ? null : $this->questionAnswers($announcement, $question, $list === 'not_answered' ? 'not_answered' : null, $filters);
        }

        return match ($list) {
            'viewers' => $this->viewers($announcement, 'seen', $filters),
            'unseen' => $this->viewers($announcement, 'unseen', $filters),
            'snoozed' => $this->snoozers($announcement, $filters),
            'likers' => $this->likers($announcement, $filters),
            'comments' => $this->comments($announcement, $filters),
        };
    }

    /** That id on this post, or (no id) the post's first one; null when there's none. */
    private function pick($relation, ?int $id)
    {
        return $id !== null ? $relation->whereKey($id)->first() : $relation->first();
    }

    /** `{data, meta}` — the one page shape every report list uses. */
    public static function paginated($query, int $perPage, int $page): array
    {
        if ($query === null) {
            return ['data' => [], 'meta' => ['current_page' => 1, 'per_page' => $perPage, 'total' => 0, 'last_page' => 1]];
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        return [
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ];
    }

    private function summary(Announcement $announcement, array $filters): array
    {
        $audience = $this->audience($announcement, $filters)->count();
        $views = $this->scoped($announcement->userStates()->whereNotNull('seen_at'), $filters, 'seen_at')->count();
        $comments = fn () => $this->scoped($announcement->comments(), $filters, 'created_at');
        $pollIds = $announcement->polls()->pluck('id');
        $questionIds = $announcement->questions()->pluck('id');

        return [
            'audience_count' => $audience,
            'views_count' => $views,
            'view_rate' => $audience > 0 ? round($views / $audience * 100, 1) : 0.0,
            'snoozed_count' => $this->scoped($announcement->userStates()->whereNotNull('snoozed_at'), $filters, 'snoozed_at')->count(),
            'likes_count' => $this->scoped($announcement->likes(), $filters, 'created_at')->count(),
            'comments_count' => $comments()->count(),
            'commenters_count' => $comments()->distinct()->count('user_id'),
            'mentions_count' => $this->scoped(
                AnnouncementMention::query()->whereHasMorph('mentionable', [AnnouncementComment::class], fn ($q) => $q->where('announcement_id', $announcement->id)),
                $filters,
                'created_at',
            )->count(),
            // People who voted on any of its polls / answers to all its questions; null without any.
            'poll_voters' => $pollIds->isEmpty() ? null : $this->scoped(AnnouncementPollVote::query()->whereIn('poll_id', $pollIds), $filters, 'created_at')->distinct()->count('user_id'),
            'question_answers' => $questionIds->isEmpty() ? null : $this->scoped(AnnouncementQuestionAnswer::query()->whereIn('question_id', $questionIds), $filters, 'updated_at')->count(),
        ];
    }

    /** seen = who saw it and when (newest first); unseen = audience members who haven't. */
    private function viewers(Announcement $announcement, string $status, array $filters)
    {
        if ($status === 'unseen') {
            return $this->audience($announcement, $filters)
                ->whereNotIn('id', AnnouncementUserState::query()
                    ->where('announcement_id', $announcement->id)
                    ->whereNotNull('seen_at')
                    ->select('user_id'))
                ->select('id', 'name', 'email')
                ->orderBy('name')
                ->orderBy('id');
        }

        return $this->scoped(
            User::query()
                ->join('announcement_user_states as s', 's.user_id', '=', 'users.id')
                ->where('s.announcement_id', $announcement->id)
                ->whereNotNull('s.seen_at'),
            $filters,
            's.seen_at',
            'users.id',
        )
            ->select('users.id', 'users.name', 'users.email', 's.seen_at')
            ->orderByDesc('s.seen_at')
            ->orderBy('users.id');
    }

    /** Who pressed "Remind me later" and when (newest first), and when they saw it after (null = not yet). */
    private function snoozers(Announcement $announcement, array $filters)
    {
        return $this->scoped(
            User::query()
                ->join('announcement_user_states as s', 's.user_id', '=', 'users.id')
                ->where('s.announcement_id', $announcement->id)
                ->whereNotNull('s.snoozed_at'),
            $filters,
            's.snoozed_at',
            'users.id',
        )
            ->select('users.id', 'users.name', 'users.email', 's.snoozed_at', 's.seen_at')
            ->orderByDesc('s.snoozed_at')
            ->orderBy('users.id');
    }

    private function likers(Announcement $announcement, array $filters)
    {
        return $this->scoped(
            User::query()
                ->join('announcement_likes as l', 'l.user_id', '=', 'users.id')
                ->where('l.likeable_type', $announcement->getMorphClass())
                ->where('l.likeable_id', $announcement->id),
            $filters,
            'l.created_at',
            'users.id',
        )
            ->select('users.id', 'users.name', 'users.email', 'l.created_at as liked_at')
            ->orderByDesc('l.created_at')
            ->orderBy('users.id');
    }

    private function comments(Announcement $announcement, array $filters)
    {
        return $this->scoped($announcement->comments()->getQuery(), $filters, 'created_at')
            ->with(['user:id,name', 'mentionedUsers:id,name'])
            ->withCount('likes')
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    private function topCommenters(Announcement $announcement, array $filters, int $limit = 5): array
    {
        return $this->scoped($announcement->comments()->getQuery(), $filters, 'created_at')
            ->selectRaw('user_id, count(*) as comments_count')
            ->groupBy('user_id')
            ->orderByDesc('comments_count')
            ->limit($limit)
            ->with('user:id,name')
            ->get()
            ->map(fn ($row) => ['user' => $row->user?->only(['id', 'name']), 'comments_count' => (int) $row->comments_count])
            ->all();
    }

    /** Full results whatever the poll's show_results flags — this is the admin view. */
    private function pollResults(Announcement $announcement, AnnouncementPoll $poll, array $filters): array
    {
        $voters = $this->scoped($poll->votes(), $filters, 'created_at')->distinct()->count('user_id');
        $audience = $this->audience($announcement, $filters)->count();

        return [
            'id' => $poll->id,
            'position' => (int) $poll->position,
            'question' => $poll->question,
            'required' => (bool) $poll->required,
            'allow_multiple' => $poll->allowsMultiple(),
            'min_choices' => $poll->min_choices,
            'max_choices' => $poll->max_choices,
            'show_results' => $poll->show_results,
            'show_results_before_vote' => $poll->show_results_before_vote,
            'closes_at' => $poll->closes_at?->toIso8601String(),
            'is_closed' => $poll->isClosed(),
            'audience_count' => $audience,
            'total_voters' => $voters,
            'not_voted_count' => max(0, $audience - $voters),
            'options' => $poll->options()
                ->withCount(['votes' => fn ($q) => $this->scoped($q, $filters, 'created_at')])
                ->get()
                ->map(fn ($option) => [
                    'id' => $option->id,
                    'label' => $option->label,
                    'votes_count' => (int) $option->votes_count,
                    'percent' => $voters > 0 ? round($option->votes_count / $voters * 100, 1) : 0.0,
                ])
                ->all(),
        ];
    }

    /** Each vote with who cast it and for what (?option_id= narrows); status not_voted = audience who didn't vote. */
    private function pollVoters(Announcement $announcement, AnnouncementPoll $poll, ?string $status, ?int $optionId, array $filters)
    {
        if ($status === 'not_voted') {
            return $this->audience($announcement, $filters)
                ->whereNotIn('id', AnnouncementPollVote::query()->where('poll_id', $poll->id)->select('user_id'))
                ->select('id', 'name', 'email')
                ->orderBy('name')
                ->orderBy('id');
        }

        return $this->scoped(
            User::query()
                ->join('announcement_poll_votes as v', 'v.user_id', '=', 'users.id')
                ->join('announcement_poll_options as o', 'o.id', '=', 'v.option_id')
                ->where('v.poll_id', $poll->id)
                ->when($optionId, fn ($q) => $q->where('v.option_id', $optionId)),
            $filters,
            'v.created_at',
            'users.id',
        )
            ->select('users.id', 'users.name', 'users.email', 'o.id as option_id', 'o.label as option_label', 'v.created_at as voted_at')
            ->orderByDesc('v.created_at')
            ->orderBy('v.id');
    }

    /** The question with its counts (admin view). */
    private function questionResults(Announcement $announcement, AnnouncementQuestion $question, array $filters): array
    {
        $answered = $this->scoped($question->answers(), $filters, 'updated_at')->count();
        $audience = $this->audience($announcement, $filters)->count();

        return [
            'id' => $question->id,
            'position' => (int) $question->position,
            'text' => $question->text,
            'required' => (bool) $question->required,
            'show_answers' => $question->show_answers,
            'show_names' => (bool) $question->show_names,
            'audience_count' => $audience,
            'answers_count' => $answered,
            'not_answered_count' => max(0, $audience - $answered),
            'answer_rate' => $audience > 0 ? round($answered / $audience * 100, 1) : 0.0,
        ];
    }

    /** Each answer with who wrote it (newest first); status not_answered = audience who didn't answer. */
    private function questionAnswers(Announcement $announcement, AnnouncementQuestion $question, ?string $status, array $filters)
    {
        if ($status === 'not_answered') {
            return $this->audience($announcement, $filters)
                ->whereNotIn('id', AnnouncementQuestionAnswer::query()->where('question_id', $question->id)->select('user_id'))
                ->select('id', 'name', 'email')
                ->orderBy('name')
                ->orderBy('id');
        }

        return $this->scoped(
            User::query()
                ->join('announcement_question_answers as qa', 'qa.user_id', '=', 'users.id')
                ->where('qa.question_id', $question->id),
            $filters,
            'qa.updated_at',
            'users.id',
        )
            ->select('users.id', 'users.name', 'users.email', 'qa.answer', 'qa.updated_at as answered_at')
            ->orderByDesc('qa.updated_at')
            ->orderBy('qa.id');
    }

    /**
     * Who the post was for: its current recipients if targeted, else everyone
     * (without the author if they left themselves out); narrowed to filters.store_id.
     */
    private function audience(Announcement $announcement, array $filters)
    {
        return $this->storeUsers($filters)
            ->when(
                $announcement->targeted,
                fn ($q) => $q->whereIn('users.id', $announcement->currentRecipients()->select('user_id')),
            )
            ->when(
                !$announcement->targeted && !$announcement->include_author && $announcement->created_by !== null,
                fn ($q) => $q->where('users.id', '!=', $announcement->created_by),
            );
    }

    /** Everyone, or only the users of filters.store_id. */
    private function storeUsers(array $filters)
    {
        $storeId = $filters['store_id'] ?? null;

        return $storeId ? $this->recipients->usersQuery([], [$storeId]) : User::query();
    }

    private function scoped($query, array $filters, string $dateColumn, string $userColumn = 'user_id')
    {
        return $query
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->where($dateColumn, '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->where($dateColumn, '<=', Carbon::parse($to)->endOfDay()))
            ->when($filters['store_id'] ?? null, fn ($q) => $q->whereIn($userColumn, $this->storeUsers($filters)->select('users.id')));
    }
}
