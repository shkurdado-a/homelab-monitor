import type { Command, ImageVersion } from '@/api/types'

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
