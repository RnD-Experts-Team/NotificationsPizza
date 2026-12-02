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
 *
 * List endpoints page as JSON, or stream every row as CSV with ?format=csv.
 */
class AnnouncementReportController extends Controller
{
    public function __construct(
        private readonly AnnouncementReportService $service,
    ) {
    }

    public function overview(AnnouncementReportFilterRequest $request): JsonResponse
    {
        return response()->json($this->service->overview($request->filters()));
    }

    public function summary(AnnouncementReportFilterRequest $request, Announcement $announcement): JsonResponse
    {
        return response()->json($this->service->summary($announcement, $request->filters()));
    }

    public function viewers(AnnouncementReportFilterRequest $request, Announcement $announcement): Response
    {
        $status = $request->validated('status') === 'unseen' ? 'unseen' : 'seen';

        return $this->listResponse(
            $request,
            $this->service->viewers($announcement, $status, $request->filters()),
            "announcement-{$announcement->id}-{$status}",
            ['id' => 'id', 'name' => 'name', 'email' => 'email', 'seen_at' => 'seen_at'],
        );
    }

    public function likers(AnnouncementReportFilterRequest $request, Announcement $announcement): Response
    {
        return $this->listResponse(
            $request,
            $this->service->likers($announcement, $request->filters()),
            "announcement-{$announcement->id}-likes",
            ['id' => 'id', 'name' => 'name', 'email' => 'email', 'liked_at' => 'liked_at'],
        );
    }

    public function comments(AnnouncementReportFilterRequest $request, Announcement $announcement): Response
    {
        $query = $this->service->comments($announcement, $request->filters());

        if ($request->wantsCsv()) {
            return $this->listResponse($request, $query, "announcement-{$announcement->id}-comments", [
                'id' => 'id',
                'user_id' => 'user_id',
                'user_name' => 'user.name',
                'body' => 'body',
                'media_type' => 'media_type',
                'likes_count' => 'likes_count',
                'created_at' => 'created_at',
            ]);
        }

        return response()->json([
            'top_commenters' => $this->service->topCommenters($announcement, $request->filters()),
            'comments' => $query->paginate($request->perPage()),
        ]);
    }

    public function poll(AnnouncementReportFilterRequest $request, Announcement $announcement): JsonResponse
    {
        $results = $this->service->pollResults($announcement, $request->filters());
        abort_if($results === null, 404, 'This announcement has no poll.');

        return response()->json($results);
    }

    public function pollVoters(AnnouncementReportFilterRequest $request, Announcement $announcement): Response
    {
        abort_unless($announcement->poll, 404, 'This announcement has no poll.');

        $status = $request->validated('status') === 'not_voted' ? 'not_voted' : null;
        $columns = $status === 'not_voted'
            ? ['id' => 'id', 'name' => 'name', 'email' => 'email']
            : ['id' => 'id', 'name' => 'name', 'email' => 'email', 'option_id' => 'option_id', 'option_label' => 'option_label', 'voted_at' => 'voted_at'];

        return $this->listResponse(
            $request,
            $this->service->pollVoters($announcement, $status, $request->validated('option_id'), $request->filters()),
            "announcement-{$announcement->id}-poll-".($status ?? 'votes'),
            $columns,
        );
    }

    /** @param  array<string, string>  $columns  CSV header => attribute path on each row */
    private function listResponse(AnnouncementReportFilterRequest $request, $query, string $filename, array $columns): Response
    {
        if (!$request->wantsCsv()) {
            return response()->json($query->paginate($request->perPage()));
        }

        return response()->streamDownload(function () use ($query, $columns) {
            $out = fopen('php://output', 'w');
            fputcsv($out, array_keys($columns));

            foreach ($query->lazy(500) as $row) {
                fputcsv($out, array_map(fn (string $path) => $this->csvValue(data_get($row, $path)), $columns));
            }

            fclose($out);
        }, "{$filename}.csv", ['Content-Type' => 'text/csv']);
    }

    private function csvValue(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        return (string) $value;
    }
}
