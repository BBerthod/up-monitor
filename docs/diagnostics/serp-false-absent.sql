-- Read-only. Run on production only after Billy's approval.
-- Due keywords and outstanding tasks: a posted task excludes a keyword from dispatch.
SELECT k.id, k.site_id, s.is_active AS site_active, k.active, k.keyword,
       k.tier, k.tier_locked, k.last_checked_at, k.next_check_at,
       t.id AS task_id, t.provider, t.provider_task_id, t.status,
       t.posted_at, t.completed_at, t.error,
       CURRENT_TIMESTAMP - t.posted_at AS task_age
FROM tracked_keywords k
JOIN sites s ON s.id = k.site_id
LEFT JOIN serp_tasks t ON t.tracked_keyword_id = k.id AND t.status = 'posted'
WHERE k.site_id IN (21, 20, 2)
ORDER BY k.site_id, k.last_checked_at NULLS FIRST, k.id, t.posted_at;

-- Ledger spending and task state, including deleted keywords, since November.
-- Compare month totals against effective KEYWORD_SERP_BUDGET_USD (default $7/team).
SELECT team_id, site_id, date_trunc('month', posted_at) AS month,
       status, count(*) AS tasks, sum(cost_usd) AS cost_usd,
       min(posted_at) AS first_posted_at, max(posted_at) AS last_posted_at,
       min(posted_at) FILTER (WHERE status = 'posted') AS oldest_outstanding_at
FROM serp_tasks
WHERE posted_at >= TIMESTAMP '2026-11-01 00:00:00'
GROUP BY team_id, site_id, date_trunc('month', posted_at), status
ORDER BY month, team_id, site_id, status;
