import type { Container, Host } from '@/api/types'

/** A container with what the table needs to know about its host. */
export interface Row extends Container {
  hostName: string
  /** The host stopped reporting: the stored state is the last known one. */
  stale: boolean
}

export type Filter = 'all' | 'running' | 'problems' | 'updates'

export interface Group {
  key: string
  /** Compose project name, or null for containers started on their own. */
  project: string | null
  hostName: string
  rows: Row[]
  /** Totals over the whole project, whatever the current filter hides. */
  total: number
  running: number
  problems: number
  updates: number
  cpuPct: number
  memMb: number
}

export function toRows(hosts: Host[]): Row[] {
  return hosts.flatMap((host) =>
    host.containers.map((container) => ({ ...container, hostName: host.name, stale: host.status !== 'up' })),
  )
}

export function matchesFilter(row: Row, filter: Filter): boolean {
  switch (filter) {
    case 'running':
      return !row.stale && row.status === 'running'
    case 'problems':
      return !row.stale && row.problem
    case 'updates':
      return row.update_available === true
    default:
      return true
  }
}

export function matchesSearch(row: Row, query: string): boolean {
  const needle = query.trim().toLowerCase()
  if (needle === '') return true
  return [row.name, row.hostName, row.image, row.project ?? '', row.service ?? ''].some((field) =>
    field.toLowerCase().includes(needle),
  )
}

/** Problems first, then stale, then the rest; by name inside each band. */
export function sortRows(rows: Row[]): Row[] {
  const band = (row: Row) => (row.stale ? 1 : row.problem ? 0 : row.status === 'running' ? 2 : 3)
  return [...rows].sort((a, b) => band(a) - band(b) || a.name.localeCompare(b.name))
}

/**
 * Groups the visible rows by compose project (per host: the same project name
 * on two machines is two deployments). Totals come from `all`, so a header
 * says "5 / 6 running" even when the filter shows one row.
 */
export function groupRows(visible: Row[], all: Row[]): Group[] {
  const keyOf = (row: Row) => `${row.hostName}/${row.project ?? ''}`
  const groups = new Map<string, Group>()

  for (const row of visible) {
    const key = keyOf(row)
    let group = groups.get(key)
    if (group === undefined) {
      const members = all.filter((candidate) => keyOf(candidate) === key)
      const live = members.filter((member) => !member.stale)
      group = {
        key,
        project: row.project,
        hostName: row.hostName,
        rows: [],
        total: members.length,
        running: live.filter((member) => member.status === 'running').length,
        problems: live.filter((member) => member.problem).length,
        updates: members.filter((member) => member.update_available === true).length,
        cpuPct: live.reduce((sum, member) => sum + (member.cpu_pct ?? 0), 0),
        memMb: live.reduce((sum, member) => sum + (member.mem_mb ?? 0), 0),
      }
      groups.set(key, group)
    }
    group.rows.push(row)
  }

  // Projects with problems first, standalone containers last.
  const rank = (group: Group) => (group.problems > 0 ? 0 : group.project === null ? 2 : 1)
  return [...groups.values()].sort(
    (a, b) => rank(a) - rank(b) || (a.project ?? '').localeCompare(b.project ?? '') || a.hostName.localeCompare(b.hostName),
  )
}

/**
 * A job that ran once and exited cleanly (a migration, an init container).
 * It is not updated on its own: it gets its new image when its stack is deployed.
 */
export function isCompletedJob(row: Container): boolean {
  return row.status === 'exited' && row.exit_code === 0
}

export function statusLabel(row: Row): string {
  if (row.stale) return 'Unknown · host offline'
  switch (row.status) {
    case 'running':
      return 'Running'
    case 'restarting':
      return `Restarting · ${row.restarts}×`
    case 'exited':
      return row.exit_code === null ? 'Exited' : row.exit_code === 0 ? 'Completed' : `Exited · code ${row.exit_code}`
    default:
      return row.status.charAt(0).toUpperCase() + row.status.slice(1)
  }
}

export function statusColor(row: Row): string {
  if (row.stale) return 'var(--faint)'
  if (row.problem) return row.status === 'restarting' ? 'var(--warn)' : 'var(--crit)'
  return row.status === 'running' ? 'var(--ok)' : 'var(--faint)'
}
