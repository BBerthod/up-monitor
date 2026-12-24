export type HeartbeatKind = 'cron' | 'backup'

export type HeartbeatState = 'healthy' | 'late' | 'failed' | 'never' | 'paused'

export type HeartbeatPingStatus = 'success' | 'fail' | 'start'

/** Why a heartbeat has an open failure alert. */
export type HeartbeatAlert = 'failure' | 'size_drop'

export interface HeartbeatPing {
    id: number
    status: HeartbeatPingStatus
    duration_seconds: number | null
    size_bytes: number | null
    exit_code: number | null
    message: string | null
    created_at: string | null
}

export interface Heartbeat {
    id: number
    name: string
    kind: HeartbeatKind
    site_id: number | null
    site_name: string | null
    expected_period_minutes: number
    grace_minutes: number
    is_active: boolean
    state: HeartbeatState
    alert: HeartbeatAlert | null
    last_ping_at: string | null
    next_due_at: string | null
    last_size_bytes: number | null
    last_duration_seconds: number | null
    created_at: string | null
    pings: HeartbeatPing[]
}

export interface HeartbeatSite {
    id: number
    name: string
}

/** Shown once, right after creation or token rotation (`flash.newHeartbeat`). */
export interface RevealedHeartbeat {
    id: number
    name: string
    kind: HeartbeatKind
    token: string
    url: string
}
