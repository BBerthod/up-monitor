<?php

namespace App\Services\Tascinx;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Enums\RecommendationLevel;
use App\Exceptions\TascinxException;
use App\Models\Insight;
use App\Models\Site;
use App\Models\SiteRecommendation;
use App\Models\Team;
use App\Models\VikunjaTaskLink;
use App\Services\FixPromptService;
use App\Services\TaskLinkObserver;
use App\Services\TeamSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Turns persistent monitoring problems into Tascinx cards, and keeps both sides
 * in agreement afterwards. Same policy as VikunjaTaskService, which it succeeds:
 * Up stays the inbox, the board receives WORK, and a problem earns a card by
 * PERSISTING, not by being detected.
 *
 * THREE PHASES, RUN IN ORDER
 * ──────────────────────────
 *   observe()    — shared with Vikunja (TaskLinkObserver): every live insight
 *                  refreshes or opens its link, the only place first_seen_at is set.
 *   promote()    — eligible links without a card get one.
 *   reconcile()  — cards move to "done" when the problem goes away, insights get
 *                  acknowledged when a human finishes the card.
 *
 * SHARED LINKS
 * ────────────
 * Links live in vikunja_task_links, with tascinx_item_id beside vikunja_task_id.
 * promoted_at and closed_at are shared: a link promoted to Vikunja and still
 * open has no tascinx_item_id, so it is published here at the next sweeps,
 * within the per-sweep cap.
 *
 * COLUMNS BY ROLE, NEVER BY NAME
 * ──────────────────────────────
 * Cards are created in the server's default column (the first `none` column).
 * Closing moves them to the board's `done` column, and a card sitting in a
 * `doing` column belongs to whoever put it there: Up comments, never closes.
 *
 * IDEMPOTENCE
 * ───────────
 * Every write carries `up-<link id>-<step>-<n>`, where <n> is first_seen_at as
 * a Unix timestamp: stable for one observation window, new when a recurrence
 * reopens the link. Tascinx answers a replayed request_id with the first
 * outcome — but only when the arguments are identical, so the card fields are
 * frozen in the cache under that request_id until the link is saved: a job
 * replayed after the card was created but before the link recorded it gets the
 * same card back instead of a second one.
 *
 * FAILURE POLICY
 * ──────────────
 * Tascinx is a convenience, never a dependency. A TascinxException is logged and
 * the sweep moves on to the next link; a rate limit stops every remote call of
 * this instance until the next sweep, with no immediate retry.
 */
class TascinxTaskService
{
    /** Column roles (ColumnRole in the Tascinx domain, packages/domain/src/rules.ts). */
    private const ROLE_DONE = 'done';

    private const ROLE_DOING = 'doing';

    /** Field bounds of create_item (packages/domain/src/mcp-tools.ts). */
    private const MAX_TITLE = 500;

    private const MAX_BODY = 100_000;

    /** How long frozen card fields wait for a replay before being rebuilt. */
    private const FROZEN_FIELDS_DAYS = 7;

    private bool $rateLimited = false;

    /** @var array<string, string>|null Column id (lowercase) => role, read once per instance. */
    private ?array $columnRoles = null;

    public function __construct(
        private readonly TascinxClient $client,
        private readonly FixPromptService $fixPrompts,
        private readonly TaskLinkObserver $observer,
        private readonly TeamSettings $settings,
    ) {}

    /**
     * Whether cards are published for this team: the integration wired in env,
     * and not switched off by the team.
     */
    public function isEnabledFor(Team|int|null $team): bool
    {
        return $this->client->isConfigured()
            && (bool) $this->settings->get($team, 'tascinx_enabled');
    }

    /** True once Tascinx refused a call for rate limiting: nothing more is sent until the next sweep. */
    public function isRateLimited(): bool
    {
        return $this->rateLimited;
    }

    // -------------------------------------------------------------------------
    // Phase 1 — observe
    // -------------------------------------------------------------------------

    /** @return int Number of links touched. */
    public function observe(Team $team): int
    {
        return $this->observer->observe($team, $this->reopenCooldownHours(), 'Tascinx');
    }

    // -------------------------------------------------------------------------
    // Phase 2 — promote
    // -------------------------------------------------------------------------

    /** @return int Number of cards created. */
    public function promote(Team $team): int
    {
        if ($this->rateLimited) {
            return 0;
        }

        $candidates = VikunjaTaskLink::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->whereNull('closed_at')
            ->whereNull('tascinx_item_id')
            ->orderBy('first_seen_at')
            ->get()
            ->filter(fn (VikunjaTaskLink $link): bool => $this->isEligible($link));

        // Flood guard: the oldest sightings go first, the rest follow next sweep.
        $cap = (int) config('tascinx.promotion.max_per_run', 5);
        $created = 0;

        foreach ($candidates->take($cap) as $link) {
            try {
                $this->createCard($link);
                $created++;
            } catch (TascinxException $e) {
                // Left pending on purpose: the next sweep retries it.
                $this->logFailure('Tascinx promotion failed', $link, $e);

                if ($this->rateLimited) {
                    break;
                }
            }
        }

        if ($candidates->count() > $cap) {
            Log::info('Tascinx promotion capped', [
                'team_id' => $team->id,
                'eligible' => $candidates->count(),
                'promoted' => $created,
                'deferred' => $candidates->count() - $cap,
            ]);
        }

        return $created;
    }

    /**
     * Does this problem deserve a card yet? Type veto, severity, then age —
     * the same gates as VikunjaTaskService::isEligible, on the tascinx config.
     */
    public function isEligible(VikunjaTaskLink $link): bool
    {
        $type = $link->insight_type;
        $typeValue = $type instanceof InsightType ? $type->value : (string) $type;

        if (in_array($typeValue, (array) config('tascinx.promotion.never_types', []), true)) {
            return false;
        }

        // Nothing bypasses the severity gate: deadline types skip the delay only.
        $severity = $link->severity instanceof InsightSeverity
            ? $link->severity->value
            : (string) $link->severity;

        if (! in_array($severity, (array) config('tascinx.promotion.severities', ['critical']), true)) {
            return false;
        }

        if (in_array($typeValue, (array) config('tascinx.promotion.immediate_types', []), true)) {
            return true;
        }

        $threshold = in_array($typeValue, (array) config('tascinx.promotion.transient_types', []), true)
            ? (int) config('tascinx.promotion.transient_persistence_hours', 24)
            : (int) config('tascinx.promotion.persistence_hours', 6);

        return $link->ageInHours() >= $threshold;
    }

    /**
     * Publish one problem on demand, bypassing the persistence gate: a human
     * looking at the insight has already decided it is work.
     *
     * Idempotent: a link that already has its card, or that was closed within
     * the reopen cooldown, gets nothing new. The caller tells the two apart by
     * the returned link's tascinx_item_id.
     *
     * @throws TascinxException
     */
    public function promoteManually(Insight $insight): VikunjaTaskLink
    {
        $team = Team::findOrFail($insight->team_id);

        $this->observer->observeOne($team, $insight, $this->reopenCooldownHours());

        $link = VikunjaTaskLink::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('scope_key', VikunjaTaskLink::scopeKeyFor($insight))
            ->firstOrFail();

        if ($link->closed_at === null && $link->tascinx_item_id === null) {
            $this->createCard($link);
        }

        return $link->refresh();
    }

    /**
     * Put a recommendation of the weekly analysis on the board, on demand.
     *
     * Idempotent: a recommendation that already carries a Tascinx card creates
     * nothing and returns it. The request id is stable per recommendation, so a
     * replay after a crash between the call and the save gets the same card back.
     *
     * @return string The Tascinx item id.
     *
     * @throws TascinxException when Tascinx refuses the card or answers without an id.
     */
    public function createForRecommendation(SiteRecommendation $recommendation): string
    {
        if ($recommendation->tascinx_item_id !== null) {
            return $recommendation->tascinx_item_id;
        }

        $site = $recommendation->site ?? Site::withoutGlobalScopes()->findOrFail($recommendation->site_id);
        $subject = $site->alias ?: $site->primary_domain;
        $title = (string) $recommendation->title;

        $item = $this->client->createItem((string) config('tascinx.board_id'), [
            'title' => mb_substr($subject ? "[{$subject}] {$title}" : $title, 0, self::MAX_TITLE),
            'body' => $this->recommendationBody($recommendation, $site),
            'priority' => match ($recommendation->impact) {
                RecommendationLevel::HIGH => 3,
                RecommendationLevel::MEDIUM => 2,
                default => 1,
            },
        ], sprintf('up-rec-%d-create', $recommendation->id));

        $itemId = $item['id'] ?? null;

        if (! is_string($itemId) || $itemId === '') {
            throw new TascinxException('Tascinx returned an item without an id');
        }

        $recommendation->update(['tascinx_item_id' => $itemId]);

        return $itemId;
    }

    /** Plain text, like an insight card's body: Tascinx renders no Markdown nor HTML. */
    private function recommendationBody(SiteRecommendation $recommendation, Site $site): string
    {
        $parts = ["Recommandation de l'analyse hebdomadaire — {$recommendation->kind->value}"
            .($recommendation->facet !== null ? " · {$recommendation->facet}" : '').'.'];

        if ($recommendation->detail !== null && $recommendation->detail !== '') {
            $parts[] = "Détail\n{$recommendation->detail}";
        }

        if ($recommendation->evidence !== null && $recommendation->evidence !== '') {
            $parts[] = "Preuve\n{$recommendation->evidence}";
        }

        $parts[] = 'Impact : '.($recommendation->impact?->value ?? 'n/a')
            .' · effort : '.($recommendation->effort?->value ?? 'n/a');
        $parts[] = 'Fiche du site dans Up : '.route('sites.show', $site);

        return mb_substr(implode("\n\n", $parts), 0, self::MAX_BODY);
    }

    private function createCard(VikunjaTaskLink $link): void
    {
        $requestId = $this->requestId($link, 'create');
        $frozenKey = "tascinx:create:{$requestId}";

        // The fix prompt carries volatile facts (detection time, repo lookup):
        // rebuilt on a replay, it would differ, and Tascinx would take it for a
        // new call — a second card. The first attempt's fields are reused instead.
        $fields = Cache::get($frozenKey);

        if (! is_array($fields)) {
            $fields = $this->cardFields($link);
            Cache::put($frozenKey, $fields, now()->addDays(self::FROZEN_FIELDS_DAYS));
        }

        $item = $this->client->createItem((string) config('tascinx.board_id'), $fields, $requestId);
        $itemId = $item['id'] ?? null;

        if (! is_string($itemId) || $itemId === '') {
            throw new TascinxException('Tascinx returned an item without an id');
        }

        $link->update([
            'tascinx_item_id' => $itemId,
            // Shared with Vikunja: a link it already promoted keeps its date.
            'promoted_at' => $link->promoted_at ?? now(),
        ]);

        Cache::forget($frozenKey);
    }

    // -------------------------------------------------------------------------
    // Phase 3 — reconcile
    // -------------------------------------------------------------------------

    /**
     *   card deleted or archived by hand  → close the link, stop polling a ghost
     *   card finished by a human          → acknowledge the insight
     *   problem gone from Up              → move the card to done, with a comment
     *
     * @return array{closed:int,acknowledged:int}
     */
    public function reconcile(Team $team): array
    {
        $outcome = ['closed' => 0, 'acknowledged' => 0];

        if ($this->rateLimited) {
            return $outcome;
        }

        $links = VikunjaTaskLink::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->whereNull('closed_at')
            ->whereNotNull('tascinx_item_id')
            ->orderBy('id')
            ->get();

        if ($links->isEmpty()) {
            return $outcome;
        }

        try {
            $roles = $this->columnRoles();
        } catch (TascinxException $e) {
            // Without the column roles, neither "done" nor the in-progress lock
            // can be read: the whole phase waits for the next sweep.
            $this->logFailure('Tascinx reconciliation skipped: boards unreadable', null, $e);

            return $outcome;
        }

        foreach ($links as $link) {
            try {
                $one = $this->reconcileOne($link, $roles);
                $outcome['closed'] += $one['closed'];
                $outcome['acknowledged'] += $one['acknowledged'];
            } catch (TascinxException $e) {
                $this->logFailure('Tascinx reconciliation failed', $link, $e);

                if ($this->rateLimited) {
                    break;
                }
            }
        }

        return $outcome;
    }

    /**
     * @param  array<string, string>  $roles
     * @return array{closed:int,acknowledged:int}
     */
    private function reconcileOne(VikunjaTaskLink $link, array $roles): array
    {
        $item = $this->client->getItem((string) $link->tascinx_item_id);

        // Deleted, archived, or moved to another board by hand: nothing left to
        // synchronise, and polling it again would only loop.
        if ($item === null
            || ($item['archived_at'] ?? null) !== null
            || strcasecmp((string) ($item['board_id'] ?? config('tascinx.board_id')), (string) config('tascinx.board_id')) !== 0) {
            $link->update(['closed_at' => now(), 'close_reason' => 'abandoned']);

            return ['closed' => 1, 'acknowledged' => 0];
        }

        $role = $roles[strtolower((string) ($item['column_id'] ?? ''))] ?? null;

        // Someone did the work: acknowledge the insight so Up's triage badge
        // agrees with the board.
        if (($item['done_at'] ?? null) !== null || $role === self::ROLE_DONE) {
            $acknowledged = 0;

            $insight = $link->insight_id !== null
                ? Insight::withoutGlobalScopes()->find($link->insight_id)
                : null;

            if ($insight !== null && $insight->acknowledged_at === null) {
                $insight->update(['acknowledged_at' => now()]);
                $acknowledged = 1;
            }

            $link->update(['closed_at' => now(), 'close_reason' => 'done_in_tascinx']);

            return ['closed' => 1, 'acknowledged' => $acknowledged];
        }

        $staleAfter = (int) config('tascinx.reconcile.resolved_after_hours', 2);

        if (! $link->last_seen_at->copy()->addHours($staleAfter)->isPast()) {
            return ['closed' => 0, 'acknowledged' => 0];
        }

        return ['closed' => $this->closeResolved($link, $role, $roles), 'acknowledged' => 0];
    }

    /**
     * Close a card whose problem has disappeared — unless it sits in a `doing`
     * column: then it belongs to whoever moved it there, and Up only says its
     * piece in a comment.
     *
     * Comment, then move, then record: both writes are idempotent, so a failure
     * anywhere is replayed by the next sweep without a second comment. (Vikunja
     * had to close first because its comment was not; that is no longer the case.)
     *
     * @param  array<string, string>  $roles
     * @return int 1 if the card was moved to done, 0 if it was only commented.
     */
    private function closeResolved(VikunjaTaskLink $link, ?string $role, array $roles): int
    {
        $itemId = (string) $link->tascinx_item_id;
        // A fixed date rather than "2 hours ago": the comment must be identical
        // on a replay, or Tascinx would post it twice.
        $since = $link->last_seen_at->copy()->utc()->format('Y-m-d H:i').' UTC';

        if ($role === self::ROLE_DOING) {
            $this->client->comment(
                $itemId,
                "Up ne détecte plus ce problème (dernière occurrence le {$since}). "
                .'La carte est en cours : elle reste ouverte, à toi de la clore.',
                $this->requestId($link, 'locked'),
            );

            // Not closed, but no longer worth re-commenting on every sweep.
            $link->update(['closed_at' => now(), 'close_reason' => 'resolved']);

            return 0;
        }

        $doneColumn = array_search(self::ROLE_DONE, $roles, true);

        if ($doneColumn === false) {
            throw new TascinxException('Tascinx board has no column with role done');
        }

        $this->client->comment(
            $itemId,
            "Résolu : Up ne détecte plus ce problème (dernière occurrence le {$since}). Carte fermée automatiquement.",
            $this->requestId($link, 'resolved'),
        );

        $this->client->moveItem($itemId, (string) $doneColumn, $this->requestId($link, 'close'));

        $link->update(['closed_at' => now(), 'close_reason' => 'resolved']);

        return 1;
    }

    /**
     * Roles of the configured board's columns, in board order (the first `done`
     * column wins). Read once per service instance, i.e. once per sweep.
     *
     * @return array<string, string>
     */
    private function columnRoles(): array
    {
        if ($this->columnRoles !== null) {
            return $this->columnRoles;
        }

        $boardId = (string) config('tascinx.board_id');
        $board = collect($this->client->boards())
            ->first(fn (array $b): bool => strcasecmp((string) ($b['id'] ?? ''), $boardId) === 0);

        $roles = [];

        foreach ($board['columns'] ?? [] as $column) {
            $roles[strtolower((string) ($column['id'] ?? ''))] = (string) ($column['role'] ?? 'none');
        }

        return $this->columnRoles = $roles;
    }

    // -------------------------------------------------------------------------
    // Card content
    // -------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function cardFields(VikunjaTaskLink $link): array
    {
        return array_filter([
            'title' => $this->cardTitle($link),
            'body' => $this->cardBody($link),
            'priority' => $this->cardPriority($link),
            'due_at' => $this->dueAt($link),
        ], fn (mixed $value): bool => $value !== null);
    }

    private function cardTitle(VikunjaTaskLink $link): string
    {
        // Site::$name is an accessor returning the nullable alias, hence the
        // explicit fallback to primary_domain.
        $subject = $link->site?->alias
            ?: $link->site?->primary_domain
            ?: $link->server?->name
            ?: $link->monitor?->name
            ?: null;

        $title = (string) $link->title;

        return mb_substr($subject !== null ? "[{$subject}] {$title}" : $title, 0, self::MAX_TITLE);
    }

    /**
     * Tascinx priorities run 0 (none) to 3 (high), labelled Aucune, Basse,
     * Normale, Haute (apps/web/src/inbox/triage.ts). Same ladder as the Vikunja
     * one (urgent / high / medium), one step per severity.
     */
    private function cardPriority(VikunjaTaskLink $link): int
    {
        $severity = $link->severity instanceof InsightSeverity
            ? $link->severity
            : InsightSeverity::tryFrom((string) $link->severity);

        return match ($severity) {
            InsightSeverity::CRITICAL => 3,
            InsightSeverity::WARNING => 2,
            default => 1,
        };
    }

    /**
     * A real deadline only when the problem has one: inventing due dates for
     * everything else would make the board's overdue filter meaningless.
     */
    private function dueAt(VikunjaTaskLink $link): ?string
    {
        $payload = $link->insight?->payload ?? [];

        foreach (['expires_at', 'expiry_date', 'valid_until'] as $field) {
            if (! isset($payload[$field]) || ! is_string($payload[$field])) {
                continue;
            }

            try {
                return Carbon::parse($payload[$field])->toIso8601ZuluString();
            } catch (\Throwable) {
                // Unparseable date: a card without a due date beats a failed creation.
            }
        }

        return null;
    }

    /**
     * Plain text: Tascinx shows bodies as-is, line breaks kept
     * (whitespace-pre-wrap in apps/web/src/item/NoteView.tsx), with no Markdown
     * nor HTML rendering. The fix prompt sits between two marker lines so it
     * can be copied in one go.
     */
    private function cardBody(VikunjaTaskLink $link): string
    {
        $type = $link->insight_type instanceof InsightType
            ? $link->insight_type->label()
            : (string) $link->insight_type;

        $severity = $link->severity instanceof InsightSeverity
            ? $link->severity->label()
            : (string) $link->severity;

        $since = $link->first_seen_at->copy()->utc()->format('Y-m-d H:i').' UTC';

        $parts = ["Détecté par Up — {$type} · {$severity} · observé depuis le {$since}."];

        $insight = $link->insight;

        if ($insight !== null) {
            $parts[] = "Prompt de correction, à coller dans Claude Code :\n\n"
                ."----- début du prompt -----\n"
                .$this->fixPrompts->forInsight($insight)
                ."\n----- fin du prompt -----";
        }

        $parts[] = 'Carte créée et suivie automatiquement par Up. Elle se fermera seule si le problème disparaît.';

        return mb_substr(implode("\n\n", $parts), 0, self::MAX_BODY);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * `up-<link id>-<step>-<n>`: <n> is first_seen_at as a Unix timestamp, so a
     * recurrence (which resets first_seen_at) never replays a closed window's call.
     */
    private function requestId(VikunjaTaskLink $link, string $step): string
    {
        return sprintf('up-%d-%s-%d', $link->id, $step, $link->first_seen_at->getTimestamp());
    }

    private function reopenCooldownHours(): int
    {
        return (int) config('tascinx.reconcile.reopen_cooldown_hours', 24);
    }

    /** The exception message only carries a status and a code: never the key, the URL nor a body. */
    private function logFailure(string $message, ?VikunjaTaskLink $link, TascinxException $e): void
    {
        if ($e->isRateLimited()) {
            $this->rateLimited = true;
        }

        Log::warning($message, array_filter([
            'link_id' => $link?->id,
            'scope_key' => $link?->scope_key,
            'item_id' => $link?->tascinx_item_id,
            'error' => $e->getMessage(),
            'rate_limited' => $e->isRateLimited() ?: null,
        ], fn (mixed $value): bool => $value !== null));
    }
}
