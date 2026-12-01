import type { Command, ImageVersion } from '@/api/types'
import { duration } from './format'

/** The version when the image declares one, otherwise the start of its digest. */
export function versionLabel(image: ImageVersion | null): string {
  if (image === null) return '—'
  if (image.version !== null && image.version !== '') return image.version
  const digest = image.digest?.replace(/^sha256:/, '').slice(0, 12)
  return digest ? digest : 'unknown'
}

export function isActive(command: Command): boolean {
  return command.status === 'pending' || command.status === 'running'
}

export const COMMAND_STATUS: Record<Command['status'], { text: string; tone: string }> = {
  pending: { text: 'Waiting for the agent', tone: 'info' },
  running: { text: 'Running', tone: 'info' },
  succeeded: { text: 'Succeeded', tone: 'ok' },
  failed: { text: 'Failed', tone: 'crit' },
}

/** "Update of homeassistant · 2026.11.2 → 2026.11.3"; versions only when both are known. */
export function commandTitle(command: Command): string {
  const what = `${command.type === 'update' ? 'Update' : 'Rollback'} of ${command.container_name}`
  return command.from_version && command.to_version ? `${what} · ${command.from_version} → ${command.to_version}` : what
}

/** The agent repeats its progress every 10 seconds; after this long it is overdue. */
const SILENT_AFTER_MS = 45_000

/**
 * What a command that has not finished is doing, and whether the agent still
 * says so. A long download and a dead agent are both "running" otherwise.
 */
export function commandProgress(command: Command, now: number): { text: string; silent: string | null } | null {
  if (command.status === 'pending') {
    return { text: `Waiting for the agent to pick it up · ${duration((now - Date.parse(command.created_at)) / 1000)}`, silent: null }
  }
  if (command.status !== 'running') return null

  const started = Date.parse(command.claimed_at ?? command.created_at)
  const text = `${command.step ?? 'Working'} · ${duration((now - started) / 1000)}`
  // An agent that never reports progress is an older one, not a silent one.
  const quiet = command.progress_at === null ? 0 : now - Date.parse(command.progress_at)
  return {
    text,
    silent: quiet > SILENT_AFTER_MS ? `The agent has not reported for ${duration(quiet / 1000)}. It may have stopped or lost the connection.` : null,
  }
}
