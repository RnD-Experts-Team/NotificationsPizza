<?php

namespace App\Http\Controllers;

use App\Http\Requests\Announcement\AnnouncementReportFilterRequest;
use App\Models\Announcement;
use App\Services\Announcement\AnnouncementReportService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin-only. Access is a pizzasys route rule on /announcements/reports/*,
 * like every other route in this service — no role check here.
 */
class AnnouncementReportController extends Controller
{
    /** CSV header => attribute path on each row, per list. */
    private const CSV_COLUMNS = [
        'viewers' => ['id' => 'id', 'name' => 'name', 'email' => 'email', 'seen_at' => 'seen_at'],
        'unseen' => ['id' => 'id', 'name' => 'name', 'email' => 'email'],
        'snoozed' => ['id' => 'id', 'name' => 'name', 'email' => 'email', 'snoozed_at' => 'snoozed_at', 'seen_at' => 'seen_at'],
        'likers' => ['id' => 'id', 'name' => 'name', 'email' => 'email', 'liked_at' => 'liked_at'],
        'comments' => [
            'id' => 'id',
            'user_id' => 'user_id',
            'user_name' => 'user.name',
            'body' => 'body',
            'media_type' => 'media_type',
            'likes_count' => 'likes_count',
            'created_at' => 'created_at',
            'parent_id' => 'parent_id', // empty = a comment, a number = a reply to that comment
        ],
        'voters' => ['id' => 'id', 'name' => 'name', 'email' => 'email', 'option_id' => 'option_id', 'option_label' => 'option_label', 'voted_at' => 'voted_at'],
        'not_voted' => ['id' => 'id', 'name' => 'name', 'email' => 'email'],
        'answers' => ['id' => 'id', 'name' => 'name', 'email' => 'email', 'answer' => 'answer', 'answered_at' => 'answered_at'],
        'not_answered' => ['id' => 'id', 'name' => 'name', 'email' => 'email'],
    ];

    public function __construct(
        private readonly AnnouncementReportService $service,
    ) {
    }

    public function overview(AnnouncementReportFilterRequest $request): JsonResponse
    {
        return response()->json($this->service->overview($request->filters()));
    }

    /**
     * No `list`: the whole report, every list on page 1.
     * `list=...` (+ `page`): that one list's page. `format=csv&list=...`: every row of it.
     */
    public function show(AnnouncementReportFilterRequest $request, Announcement $announcement): Response
    {
        $list = $request->validated('list');

        if ($list === null) {
            return response()->json($this->service->full($announcement, $request->filters(), $request->perPage()));
        }

        $query = $this->service->listQuery($announcement, $list, $request->filters(), $request->validated('option_id'), array_filter([
            'poll_id' => $request->validated('poll_id'),
            'question_id' => $request->validated('question_id'),
        ]));
        abort_if($query === null, 404, in_array($list, ['answers', 'not_answered'], true) ? 'This announcement has no question.' : 'This announcement has no poll.');

        if (!$request->wantsCsv()) {
            return response()->json(AnnouncementReportService::paginated($query, $request->perPage(), $request->pageNumber()));
        }

        $columns = self::CSV_COLUMNS[$list];

        return response()->streamDownload(function () use ($query, $columns) {
            $out = fopen('php://output', 'w');
            fputcsv($out, array_keys($columns));

            foreach ($query->lazy(500) as $row) {
                fputcsv($out, array_map(fn (string $path) => $this->csvValue(data_get($row, $path)), $columns));
            }

            fclose($out);
        }, "announcement-{$announcement->id}-{$list}.csv", ['Content-Type' => 'text/csv']);
    }

    private function csvValue(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        return (string) $value;
    }
}
