<?php

namespace App\Http\Controllers;

use App\Enums\IngestEventLevel;
use App\Enums\IngestEventType;
use App\Enums\IngestIssueStatus;
use App\Http\Requests\UpdateIngestIssueRequest;
use App\Models\IngestEvent;
use App\Models\IngestIssue;
use App\Models\IngestSource;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class EventController extends Controller
{
    public function index(Request $request): Response
    {
        $teamId = $request->user()->team_id;

        $sources = IngestSource::query()
            ->select('id', 'name')
            ->orderBy('name')
            ->get();

        $view = $request->input('view') === 'raw' ? 'raw' : 'issues';

        $status = $request->input('status', IngestIssueStatus::OPEN->value);
        if ($status !== 'all' && IngestIssueStatus::tryFrom((string) $status) === null) {
            $status = IngestIssueStatus::OPEN->value;
        }

        $query = IngestEvent::query()
            ->join('ingest_sources', 'ingest_events.source_id', '=', 'ingest_sources.id')
            ->select([
                'ingest_events.*',
                'ingest_sources.name as source_name',
                'ingest_sources.team_id',
            ])
            ->where('ingest_sources.team_id', $teamId);

        // Filters
        if ($request->filled('source_id')) {
            $query->where('ingest_events.source_id', $request->input('source_id'));
        }

        if ($request->filled('level')) {
            $query->where('ingest_events.level', $request->input('level'));
        }

        if ($request->filled('type')) {
            $query->where('ingest_events.type', $request->input('type'));
        }

        if ($request->filled('issue_id')) {
            $query->where('ingest_events.issue_id', (int) $request->input('issue_id'));
        }

        if ($request->filled('from')) {
            $query->where('ingest_events.occurred_at', '>=', $request->input('from'));
        }

        if ($request->filled('to')) {
            $query->where('ingest_events.occurred_at', '<=', $request->input('to').' 23:59:59');
        }

        $query->orderByDesc('ingest_events.occurred_at');

        $issuesQuery = IngestIssue::query()
            ->join('ingest_sources', 'ingest_issues.source_id', '=', 'ingest_sources.id')
            ->select([
                'ingest_issues.id',
                'ingest_issues.source_id',
                'ingest_sources.name as source_name',
                'ingest_issues.type',
                'ingest_issues.level',
                'ingest_issues.title',
                'ingest_issues.sample_message',
                'ingest_issues.occurrences',
                'ingest_issues.first_seen_at',
                'ingest_issues.last_seen_at',
                'ingest_issues.status',
                'ingest_issues.resolved_at',
            ])
            ->where('ingest_sources.team_id', $teamId);

        if ($request->filled('source_id')) {
            $issuesQuery->where('ingest_issues.source_id', $request->input('source_id'));
        }

        if ($request->filled('level')) {
            $issuesQuery->where('ingest_issues.level', $request->input('level'));
        }

        if ($request->filled('type')) {
            $issuesQuery->where('ingest_issues.type', $request->input('type'));
        }

        if ($status !== 'all') {
            $issuesQuery->where('ingest_issues.status', $status);
        }

        $issuesQuery->orderByDesc('ingest_issues.last_seen_at')->orderByDesc('ingest_issues.id');

        $alertCount = IngestIssue::query()
            ->join('ingest_sources', 'ingest_issues.source_id', '=', 'ingest_sources.id')
            ->where('ingest_sources.team_id', $teamId)
            ->where('ingest_issues.status', IngestIssueStatus::OPEN->value)
            ->whereIn('ingest_issues.level', [IngestEventLevel::CRITICAL->value, IngestEventLevel::EMERGENCY->value])
            ->where('ingest_issues.last_seen_at', '>=', now()->subHours(24))
            ->count();

        return Inertia::render('Events/Index', [
            'issues' => $issuesQuery->cursorPaginate(50, cursorName: 'issues_cursor')->withQueryString(),
            'events' => $query->cursorPaginate(50)->withQueryString(),
            'sources' => $sources,
            'alertCount' => $alertCount,
            'levels' => collect(IngestEventLevel::cases())->map(fn ($l) => ['value' => $l->value, 'label' => $l->label()]),
            'types' => collect(IngestEventType::cases())->map(fn ($t) => ['value' => $t->value, 'label' => $t->label()]),
            'statuses' => collect(IngestIssueStatus::cases())->map(fn ($s) => ['value' => $s->value, 'label' => $s->label()]),
            'filters' => array_merge(
                $request->only(['source_id', 'level', 'type', 'from', 'to']),
                ['view' => $view, 'status' => $status, 'issue_id' => $request->input('issue_id')],
            ),
        ]);
    }

    public function updateIssue(UpdateIngestIssueRequest $request, IngestIssue $issue): RedirectResponse
    {
        $status = IngestIssueStatus::from($request->validated('status'));

        $issue->update([
            'status' => $status,
            'resolved_at' => $status === IngestIssueStatus::RESOLVED ? now() : null,
        ]);

        return back();
    }
}
