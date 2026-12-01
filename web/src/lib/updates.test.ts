import { describe, expect, it } from 'vitest'
import type { Command } from '@/api/types'
import { commandProgress, commandTitle, isActive, versionLabel } from './updates'

function command(overrides: Partial<Command> = {}): Command {
  return {
    id: '0193-test', host_id: 1, type: 'update', status: 'pending', container_name: 'homeassistant',
    image: 'ghcr.io/home-assistant/home-assistant:stable', from_version: null, to_version: null, output: null, step: null, progress_at: null,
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

describe('commandProgress', () => {
  const now = Date.parse('2026-12-01T12:03:00Z')
  const running = { status: 'running', claimed_at: '2026-12-01T12:00:10Z' } as const

  it('names the step and how long the command has been running', () => {
    const progress = commandProgress(
      command({ ...running, step: 'Downloading the new image', progress_at: '2026-12-01T12:02:55Z' }),
      now,
    )
    expect(progress).toEqual({ text: 'Downloading the new image · 2 min', silent: null })
  })

  it('warns when the agent stopped reporting', () => {
    const progress = commandProgress(command({ ...running, step: 'Copying its data', progress_at: '2026-12-01T12:01:00Z' }), now)
    expect(progress?.silent).toBe('The agent has not reported for 2 min. It may have stopped or lost the connection.')
  })

  it('does not call an older agent silent', () => {
    expect(commandProgress(command(running), now)).toEqual({ text: 'Working · 2 min', silent: null })
  })

  it('counts the wait for the agent, and is done when the command is', () => {
    expect(commandProgress(command({ created_at: '2026-12-01T12:02:48Z' }), now)?.text).toBe('Waiting for the agent to pick it up · 12 s')
    expect(commandProgress(command({ status: 'succeeded' }), now)).toBeNull()
  })
})
