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
  /** The agent on this host accepts update and rollback commands. */
  updates_enabled: boolean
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
  /** Version label of the running image; null when the image declares none. */
  image_version: string | null
  remote_version: string | null
  /** null: unknown (never checked, check failed, or a locally built image). */
  update_available: boolean | null
  /** false: cannot be updated from the monitor; the update dialog says why. */
  updatable: boolean
  /** The agent kept the previous image, so the last update can be undone. */
  rollback_available: boolean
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

/** An update or rollback the agent was asked to perform on its host. */
export interface Command {
  id: string
  host_id: number
  type: 'update' | 'rollback'
  status: 'pending' | 'running' | 'succeeded' | 'failed'
  container_name: string
  image: string
  from_version: string | null
  to_version: string | null
  /** Plain-text log of what the agent ran. */
  output: string | null
  /** What the agent is doing right now, in its own words; older agents do not say. */
  step: string | null
  /** When the agent last reported on this command. */
  progress_at: string | null
  created_at: string
  claimed_at: string | null
  finished_at: string | null
}

export interface ImageVersion {
  version: string | null
  digest: string | null
}

export interface Release {
  tag: string
  name: string
  published_at: string | null
  url: string
  /** GitHub-flavoured markdown, as the project's maintainers wrote it. */
  body: string
}

export interface ContainerUpdate {
  container: { id: number; host_id: number; name: string; image: string; removed: boolean }
  current: ImageVersion
  /** null: no update is available. */
  next: ImageVersion | null
  update_available: boolean | null
  checked_at: string | null
  check_error: string | null
  source: string | null
  changes: {
    /** range: releases between current and next. latest: versions unknown, the newest release as a guess. */
    match: 'range' | 'latest' | 'none'
    releases: Release[]
    error: string | null
    url: string | null
  }
  can_update: boolean
  can_rollback: boolean
  /** Why an update cannot be requested, in words for the user. */
  blocked_by: string | null
  /** Pending or running on this host; may belong to another container. */
  active_command: Command | null
  /** The last finished command for this container. */
  last_command: Command | null
}

export interface Package {
  name: string
  /** Empty for a package the upgrade installs for the first time. */
  current: string
  new: string
}

export interface HostPackages {
  pending_updates: number | null
  reboot_required: boolean
  /** null: the agent on this host is too old to list packages. */
  packages: Package[] | null
  collected_at: string | null
}
