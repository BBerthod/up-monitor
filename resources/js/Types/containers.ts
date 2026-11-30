export type ContainerGroup = 'dokploy' | 'databases' | 'apps' | 'compose'

export const CONTAINER_GROUP_ORDER: ContainerGroup[] = ['dokploy', 'databases', 'apps', 'compose']

export const CONTAINER_GROUP_LABELS: Record<ContainerGroup, string> = {
    dokploy: 'Dokploy',
    databases: 'Swarm databases',
    apps: 'Swarm applications',
    compose: 'Compose projects',
}

export type ContainerStatus = 'critical' | 'warning' | 'ok' | 'stopped' | 'stale'

export type ContainerKind = 'swarm' | 'compose' | 'standalone'

export type ContainerEventType =
    | 'oom'
    | 'crash'
    | 'deploy'
    | 'rollback'
    | 'restart'
    | 'unhealthy'
    | 'recovered'

export interface ContainerSiteRef {
    id: number
    name: string | null
    domain: string
}

export interface ContainerRow {
    id: number
    key: string
    kind: ContainerKind | string
    group: ContainerGroup
    project: string | null
    name: string
    image: string | null
    state: string
    health: string
    replicas_running: number | null
    replicas_desired: number | null
    cpu_percent: number
    mem_used_mb: number
    mem_limit_mb: number | null
    mem_ratio: number | null
    started_at: string | null
    status: ContainerStatus
    alert_title: string | null
    recently_deployed: boolean
    site: ContainerSiteRef | null
    site_link_manual: boolean
}

export interface ContainerEventRow {
    id: number
    container_id: number
    container_name: string
    project: string | null
    type: ContainerEventType | string
    occurred_at: string
    exit_code: number | null
    message: string | null
}

export interface ContainerSummary {
    total: number
    running: number
    critical: number
    warning: number
    healthy: number
    with_healthcheck: number
    no_limit: number
    stopped: number
    hidden_tasks: number
    captured_at: string | null
    stale: boolean
}

export interface HostVitals {
    mem_total_mb: number | null
    containers_mem_mb: number | null
    nproc: number | null
    load_avg_1: number | null
    disk_used_gb: number | null
    disk_total_gb: number | null
}

export interface ContainerHistoryPoint {
    t: string
    mem: number
    cpu: number
    limit: number | null
}

// Moved to the shared formatters; re-exported so existing imports keep working.
export { formatCpuPercent, formatMemMb } from '@/lib/format'

export function isContainerRunning(row: Pick<ContainerRow, 'state'>): boolean {
    return row.state === 'running'
}
