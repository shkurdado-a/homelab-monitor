import { describe, expect, it } from 'vitest'
import type { Command } from '@/api/types'
import { commandTitle, isActive, versionLabel } from './updates'

function command(overrides: Partial<Command> = {}): Command {
  return {
    id: '0193-test', host_id: 1, type: 'update', status: 'pending', container_name: 'homeassistant',
    image: 'ghcr.io/home-assistant/home-assistant:stable', from_version: null, to_version: null, output: null,
    created_at: '2026-12-01T12:00:00Z', claimed_at: null, finished_at: null, ...overrides,
  }
}

describe('versionLabel', () => {
  it('prefers the version', () => {
    expect(versionLabel({ version: '2026.11.3', digest: `sha256:${'ab'.repeat(32)}` })).toBe('2026.11.3')
  })

  it('falls back to the first 12 characters of the digest', () => {
    expect(versionLabel({ version: null, digest: 'sha256:0123456789abcdef0123' })).toBe('0123456789ab')
    expect(versionLabel({ version: '', digest: 'sha256:0123456789abcdef0123' })).toBe('0123456789ab')
  })

  it('says so when nothing is known', () => {
    expect(versionLabel({ version: null, digest: null })).toBe('unknown')
    expect(versionLabel(null)).toBe('—')
  })
})

describe('commands', () => {
  it('are active until the agent reports a result', () => {
    expect(isActive(command({ status: 'pending' }))).toBe(true)
    expect(isActive(command({ status: 'running' }))).toBe(true)
    expect(isActive(command({ status: 'succeeded' }))).toBe(false)
    expect(isActive(command({ status: 'failed' }))).toBe(false)
  })

  it('are titled by type and container, with versions when both are known', () => {
    expect(commandTitle(command())).toBe('Update of homeassistant')
    expect(commandTitle(command({ to_version: '2026.11.3' }))).toBe('Update of homeassistant')
    expect(commandTitle(command({ type: 'rollback', from_version: '2026.11.3', to_version: '2026.11.2' }))).toBe(
      'Rollback of homeassistant · 2026.11.3 → 2026.11.2',
    )
  })
})
