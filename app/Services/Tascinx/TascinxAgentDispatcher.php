<?php

namespace App\Services\Tascinx;

use App\Enums\InsightSeverity;
use App\Enums\RecommendationLevel;
use App\Exceptions\TascinxException;
use App\Models\Insight;
use App\Models\Site;
use App\Models\SiteRecommendation;
use App\Models\Team;
use App\Models\VikunjaTaskLink;
use App\Services\TaskLinkObserver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * "Send to Claude" / "Send to Codex": hands one insight or one recommendation to
 * an agent by putting a card in the to-do column of the @claude board and
 * labelling it. A relay on the user's Mac reads that column and starts the
 * agent in Orca (`orca: <agent>-<host>`); Up waits for nothing.
 *
 * ORDER OF THE CALLS
 * ──────────────────
 *   list_boards → create_item (to-do column) → create_label ×3 → set_labels
 *   (`projet:` + `sphère:`) → set_labels (`orca:`).
 * The `orca:` label goes last, in a call of its own: the relay acts on it, so
 * the card never looks launchable before its project and sphere are set.
 *
 * IDEMPOTENCE, WITHOUT A NEW TABLE
 * ────────────────────────────────
 * Every write carries `up-agent-<insight|reco>-<stable id>-<agent>-<step>`. The
 * stable id of an insight is its link in vikunja_task_links (insight ids change
 * at every detection). Tascinx replays a request_id only for identical
 * arguments, so the card fields are frozen in the cache for a week, and the
 * outcome is remembered there too: a second click for the same subject and the
 * same agent returns the first card without any call.
 */
class TascinxAgentDispatcher
{
    public const AGENTS = ['claude', 'codex'];

    /** Field bounds of create_item and of a label name (Tascinx domain). */
    private const MAX_TITLE = 500;

    private const MAX_BODY = 100_000;

    private const MAX_LABEL = 50;

    private const CACHE_DAYS = 7;

    public function __construct(
        private readonly TascinxClient $client,
        private readonly TascinxTaskService $tasks,
        private readonly TaskLinkObserver $observer,
    ) {}

    /**
     * Whether the actions are offered to this team: the integration on, the
     * Claude board id and the sphere filled, and the team's own switch on.
     */
    public function isEnabledFor(Team|int|null $team): bool
    {
        return $this->tasks->isEnabledFor($team)
            && $this->filled('tascinx.agent.claude_board_id')
            && $this->filled('tascinx.agent.sphere');
    }

    /**
     * @param  'claude'|'codex'  $agent
     * @return array{item_id: string, created: bool, labels: list<string>}
     *
     * @throws ValidationException on an unknown agent.
     * @throws TascinxException when the feature is off or Tascinx refuses a call.
     */
    public function send(Insight|SiteRecommendation $subject, string $agent): array
    {
        if (! in_array($agent, self::AGENTS, true)) {
            throw ValidationException::withMessages(['agent' => 'The agent must be claude or codex.']);
        }

        if (! $this->isEnabledFor($subject->team_id)) {
            throw new TascinxException('Tascinx agent dispatch is disabled or incomplete');
        }

        $site = $subject instanceof Insight
            ? $subject->linkedSite
            : ($subject->site ?? Site::withoutGlobalScopes()->findOrFail($subject->site_id));

        $link = $subject instanceof Insight ? $this->insightLink($subject) : null;

        $base = $link !== null
            ? sprintf('up-agent-insight-%d-%s', $link->id, $agent)
            : sprintf('up-agent-reco-%d-%s', $subject->id, $agent);

        $labels = [
            $this->label('projet', $this->project($site)),
            $this->label('sphère', (string) config('tascinx.agent.sphere')),
            $this->label('orca', $agent.'-'.$this->host()),
        ];

        $sentKey = "tascinx:agent:sent:{$base}";
        $itemId = Cache::get($sentKey);

        if (is_string($itemId) && $itemId !== '') {
            return ['item_id' => $itemId, 'created' => false, 'labels' => $labels];
        }

        $boardId = (string) config('tascinx.agent.claude_board_id');
        $fields = $this->frozenFields($base, $boardId, $subject, $link, $site, $agent);

        $item = $this->client->createItem($boardId, $fields, "{$base}-create");
        $itemId = $item['id'] ?? null;

        if (! is_string($itemId) || $itemId === '') {
            throw new TascinxException('Tascinx returned an item without an id');
        }

        foreach ($labels as $i => $name) {
            $this->client->createLabel($boardId, $name, sprintf('%s-label-%d', $base, $i));
        }

        $this->client->setLabels($itemId, [$labels[0], $labels[1]], "{$base}-set-context");
        $this->client->setLabels($itemId, [$labels[2]], "{$base}-set-orca");

        Cache::put($sentKey, $itemId, now()->addDays(self::CACHE_DAYS));

        return ['item_id' => $itemId, 'created' => true, 'labels' => $labels];
    }

    // -------------------------------------------------------------------------
    // Card content
    // -------------------------------------------------------------------------

    /**
     * The card fields, built once and kept under the request id: the body holds
     * facts that move (detection window, board column), and a replay with other
     * arguments would be taken for a second card.
     *
     * @return array<string, mixed>
     */
    private function frozenFields(string $base, string $boardId, Insight|SiteRecommendation $subject, ?VikunjaTaskLink $link, ?Site $site, string $agent): array
    {
        $key = "tascinx:agent:fields:{$base}";
        $fields = Cache::get($key);

        if (is_array($fields)) {
            return $fields;
        }

        $column = $this->client->todoColumnId($boardId);

        if ($column === null) {
            throw new TascinxException('Tascinx @claude board has no to-do column');
        }

        $fields = $subject instanceof Insight
            ? $this->insightFields($subject, $link ?? throw new TascinxException('Insight without a link'), $site, $agent)
            : $this->recommendationFields($subject, $site, $agent);
        $fields['column_id'] = $column;

        // add() keeps the first writer's fields when two clicks race.
        Cache::add($key, $fields, now()->addDays(self::CACHE_DAYS));

        return Cache::get($key, $fields);
    }

    /** @return array<string, mixed> */
    private function insightFields(Insight $insight, VikunjaTaskLink $link, ?Site $site, string $agent): array
    {
        $since = $link->first_seen_at->copy()->utc()->format('Y-m-d H:i').' UTC';

        $parts = [
            $this->intro($agent),
            'Site : '.($site !== null ? $this->siteName($site) : 'aucun (problème serveur ou moniteur)'),
            'Type : '.$insight->type->label(),
            'Sévérité : '.$insight->severity->label(),
            'Message : '.$insight->title,
            "Observé depuis le {$since}.",
            'Page dans Up : '.$this->insightUrl($insight, $site),
        ];

        return [
            'title' => $this->title($site, (string) $insight->title),
            'body' => mb_substr(implode("\n", $parts), 0, self::MAX_BODY),
            'priority' => match ($insight->severity) {
                InsightSeverity::CRITICAL => 3,
                InsightSeverity::WARNING => 2,
                default => 1,
            },
        ];
    }

    /** @return array<string, mixed> */
    private function recommendationFields(SiteRecommendation $recommendation, ?Site $site, string $agent): array
    {
        $parts = [
            $this->intro($agent),
            'Site : '.($site !== null ? $this->siteName($site) : 'inconnu'),
            'Type : recommandation de l\'analyse hebdomadaire — '.$recommendation->kind->value
                .($recommendation->facet !== null ? " · {$recommendation->facet}" : ''),
            'Message : '.$recommendation->title,
            'Impact : '.($recommendation->impact?->value ?? 'n/a').' · effort : '.($recommendation->effort?->value ?? 'n/a'),
            'Vue depuis le '.$recommendation->first_seen_on?->format('Y-m-d').'.',
        ];

        if ($recommendation->detail !== null && $recommendation->detail !== '') {
            $parts[] = "Détail :\n{$recommendation->detail}";
        }

        if ($recommendation->evidence !== null && $recommendation->evidence !== '') {
            $parts[] = "Preuve :\n{$recommendation->evidence}";
        }

        $parts[] = 'Page dans Up : '.($site !== null ? route('sites.show', $site) : route('week.index'));

        return [
            'title' => $this->title($site, (string) $recommendation->title),
            'body' => mb_substr(implode("\n", $parts), 0, self::MAX_BODY),
            'priority' => match ($recommendation->impact) {
                RecommendationLevel::HIGH => 3,
                RecommendationLevel::MEDIUM => 2,
                default => 1,
            },
        ];
    }

    private function intro(string $agent): string
    {
        return 'Envoyé depuis Up à '.($agent === 'codex' ? 'Codex' : 'Claude').'.';
    }

    private function title(?Site $site, string $title): string
    {
        $subject = $site !== null ? ($site->alias ?: $site->primary_domain) : null;

        return mb_substr($subject ? "[{$subject}] {$title}" : $title, 0, self::MAX_TITLE);
    }

    private function siteName(Site $site): string
    {
        return $site->alias && $site->primary_domain
            ? "{$site->alias} ({$site->primary_domain})"
            : (string) ($site->alias ?: $site->primary_domain);
    }

    private function insightUrl(Insight $insight, ?Site $site): string
    {
        return match (true) {
            $site !== null => route('sites.show', $site),
            $insight->server_id !== null => route('servers.show', $insight->server_id),
            $insight->monitor_id !== null => route('monitors.show', $insight->monitor_id),
            default => route('inbox.index'),
        };
    }

    // -------------------------------------------------------------------------
    // Labels and identity
    // -------------------------------------------------------------------------

    /** `projet: <alias or override>`; an insight without a site goes to the fallback project. */
    private function project(?Site $site): string
    {
        $alias = $site !== null ? trim((string) $site->alias) : '';
        $overrides = (array) config('tascinx.agent.projects', []);

        $project = ($alias !== '' ? ($overrides[$alias] ?? $alias) : null)
            ?? config('tascinx.agent.fallback_project');

        return trim((string) $project) !== '' ? (string) $project : 'up';
    }

    /** `mac` unless the config says `serveur`: a stray value must not invent a destination. */
    private function host(): string
    {
        return config('tascinx.agent.host') === 'serveur' ? 'serveur' : 'mac';
    }

    private function label(string $prefix, string $value): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));

        return mb_substr("{$prefix}: {$value}", 0, self::MAX_LABEL);
    }

    /**
     * The stable identity of an insight: its observation link. Insight ids change
     * at every detection, the link survives them.
     */
    private function insightLink(Insight $insight): VikunjaTaskLink
    {
        $team = Team::findOrFail($insight->team_id);
        $cooldown = (int) config('tascinx.reconcile.reopen_cooldown_hours', 24);

        $this->observer->observeOne($team, $insight, $cooldown);

        return VikunjaTaskLink::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('scope_key', VikunjaTaskLink::scopeKeyFor($insight))
            ->firstOrFail();
    }

    private function filled(string $key): bool
    {
        $value = config($key);

        return is_scalar($value) && (string) $value !== '';
    }
}
