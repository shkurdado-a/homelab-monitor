import { describe, expect, it } from 'vitest'
import type { Container, Host } from '@/api/types'
import { groupRows, matchesFilter, matchesSearch, sortRows, statusLabel, toRows } from './containers'

let nextId = 1

function container(name: string, overrides: Partial<Container> = {}): Container {
  return {
    id: nextId++, host_id: 1, docker_id: name, name, project: null, service: null, image: `example/${name}:1`,
    image_digest: null, image_version: null, remote_version: null, update_available: false, updatable: true,
    rollback_available: false, status: 'running', restarts: 0, started_at: null,
    finished_at: null, exit_code: null, problem: false, cpu_pct: 1, mem_mb: 100, ...overrides,
  }
}

function host(name: string, status: Host['status'], containers: Container[]): Host {
  return { id: 1, name, os: null, status, last_seen_at: null, state: null, containers }
}

const hosts = [
  host('pi', 'up', [
    container('homeassistant', { project: 'smarthome', update_available: true, cpu_pct: 6.8, mem_mb: 820 }),
    container('mosquitto', { project: 'smarthome', cpu_pct: 0.2, mem_mb: 14 }),
    container('zigbee2mqtt', { project: 'smarthome', status: 'restarting', restarts: 5, problem: true, cpu_pct: null, mem_mb: null }),
    container('backup', { status: 'exited', exit_code: 0, cpu_pct: null, mem_mb: null }),
    container('uptime-kuma', { status: 'exited', exit_code: 137, problem: true, cpu_pct: null, mem_mb: null }),
  ]),
  host('nas', 'down', [container('ollama', { image: 'ollama/ollama:latest' })]),
]
const rows = toRows(hosts)
const names = (list: { name: string }[]) => list.map((row) => row.name)

describe('filters', () => {
  it('counts a container on a silent host as neither running nor a problem', () => {
    expect(names(rows.filter((row) => matchesFilter(row, 'running')))).toEqual(['homeassistant', 'mosquitto'])
    expect(names(rows.filter((row) => matchesFilter(row, 'problems')))).toEqual(['zigbee2mqtt', 'uptime-kuma'])
    expect(names(rows.filter((row) => matchesFilter(row, 'updates')))).toEqual(['homeassistant'])
    expect(rows.filter((row) => matchesFilter(row, 'all'))).toHaveLength(6)
  })

  it('searches name, host, image and project, ignoring case', () => {
    expect(names(rows.filter((row) => matchesSearch(row, ' SMART ')))).toEqual(['homeassistant', 'mosquitto', 'zigbee2mqtt'])
    expect(names(rows.filter((row) => matchesSearch(row, 'nas')))).toEqual(['ollama'])
    expect(names(rows.filter((row) => matchesSearch(row, 'ollama/')))).toEqual(['ollama'])
    expect(rows.filter((row) => matchesSearch(row, ''))).toHaveLength(6)
  })
})

describe('sortRows', () => {
  it('puts problems first and finished jobs last', () => {
    expect(names(sortRows(rows))).toEqual(['uptime-kuma', 'zigbee2mqtt', 'ollama', 'homeassistant', 'mosquitto', 'backup'])
  })
})

describe('groupRows', () => {
  it('groups by project per host, problems first, standalone last', () => {
    const groups = groupRows(rows, rows)

    expect(groups.map((group) => group.key)).toEqual(['pi/', 'pi/smarthome', 'nas/'])
    const smarthome = groups[1]!
    expect(smarthome).toMatchObject({ total: 3, running: 2, problems: 1, updates: 1, memMb: 834 })
    expect(smarthome.cpuPct).toBeCloseTo(7.0)
  })

  it('keeps project totals when the filter hides rows', () => {
    const visible = rows.filter((row) => matchesFilter(row, 'updates'))
    const groups = groupRows(visible, rows)

    expect(groups).toHaveLength(1)
    expect(names(groups[0]!.rows)).toEqual(['homeassistant'])
    expect(groups[0]).toMatchObject({ total: 3, running: 2 })
  })
})

describe('statusLabel', () => {
  it('tells a finished job from a crash and from an unknown state', () => {
    const label = (name: string) => statusLabel(rows.find((row) => row.name === name)!)

    expect(label('homeassistant')).toBe('Running')
    expect(label('zigbee2mqtt')).toBe('Restarting · 5×')
    expect(label('backup')).toBe('Completed')
    expect(label('uptime-kuma')).toBe('Exited · code 137')
    expect(label('ollama')).toBe('Unknown · host offline')
  })
})
