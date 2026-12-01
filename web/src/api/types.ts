// Shapes of the API responses, as the Laravel resources produce them.

export type Severity = 'critical' | 'warning' | 'info'

export interface User {
  id: number
  name: string
  email: string
}

export interface Disk {
  mount: string
  used_pct: number
}

export interface HostState {
  uptime_sec: number
  load: number[]
  cpu_pct: number | null
  mem_pct: number | null
  cpu_temp_c: number | null
  disks: Disk[]
  /** null: the host has no apt, so the number is unknown, not zero. */
  pending_updates: number | null
  reboot_required: boolean
  collected_at: string
}

export interface Container {
  id: number
  host_id: number
  docker_id: string
  name: string
  /** Compose project; null for a container started with `docker run`. */
  project: string | null
  service: string | null
  image: string
  image_digest: string | null
  /** null: unknown (never checked, check failed, or a locally built image). */
  update_available: boolean | null
  status: string
  restarts: number
  started_at: string | null
  finished_at: string | null
  exit_code: number | null
  problem: boolean
  cpu_pct: number | null
  mem_mb: number | null
}

export interface Host {
  id: number
  name: string
  os: string | null
  status: 'up' | 'down' | 'pending'
  last_seen_at: string | null
  state: HostState | null
  containers: Container[]
}

export interface AttentionItem {
  severity: Severity
  kind: 'alert' | 'container' | 'reboot' | 'image_updates'
  title: string
  detail: string
  host: string
  since: string | null
}

export interface Summary {
  hosts: { total: number; up: number; down: string[] }
  containers: { total: number; running: number; problems: number; by_status: Record<string, number> }
  package_updates: { total: number; hosts: string[] }
  reboot_required: string[]
  image_updates: { total: number; containers: string[] }
  alerts: { firing: number; by_severity: Partial<Record<Severity, number>> }
  attention: AttentionItem[]
}

/** [unix seconds, average over the step, maximum over the step] */
export type Point = [number, number, number]

export interface MetricSeries {
  host: string
  metric: string
  from: string
  to: string
  step_sec: number
  series: { target: string; points: Point[] }[]
}
