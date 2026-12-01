// Formatting helpers. Pure functions: everything time-dependent takes `now`.

const UNITS: [number, string][] = [
  [86400, 'd'],
  [3600, 'h'],
  [60, 'min'],
]

/** 777600 -> "9 d", 5400 -> "1 h", 42 -> "42 s". The largest whole unit only. */
export function duration(seconds: number): string {
  for (const [size, unit] of UNITS) {
    if (seconds >= size) return `${Math.floor(seconds / size)} ${unit}`
  }
  return `${Math.max(0, Math.floor(seconds))} s`
}

export function ago(iso: string | null, now: number): string {
  if (iso === null) return 'never'
  const seconds = (now - Date.parse(iso)) / 1000
  return seconds < 5 ? 'just now' : `${duration(seconds)} ago`
}

export function since(iso: string | null, now: number): string {
  return iso === null ? '—' : duration((now - Date.parse(iso)) / 1000)
}

export function percent(value: number | null, digits = 0): string {
  return value === null ? '—' : `${value.toFixed(digits)}%`
}

export function megabytes(mb: number | null): string {
  if (mb === null) return '—'
  return mb >= 1024 ? `${(mb / 1024).toFixed(1)} GB` : `${Math.round(mb)} MB`
}

export function plural(count: number, one: string, many = `${one}s`): string {
  return `${count} ${count === 1 ? one : many}`
}

/** Blue while fine, amber from 70 %, red from 90 %. */
export function loadColor(pct: number): string {
  return pct >= 90 ? 'var(--crit)' : pct >= 70 ? 'var(--warn)' : 'var(--accent)'
}

export function tempColor(celsius: number): string {
  return celsius >= 75 ? 'var(--crit)' : celsius >= 65 ? 'var(--warn)' : 'var(--accent)'
}

/** "ghcr.io/home-assistant/home-assistant:stable" stays; a digest is cut short. */
export function shortImage(image: string): string {
  return image.replace(/@sha256:([0-9a-f]{12})[0-9a-f]+$/, '@sha256:$1…')
}
