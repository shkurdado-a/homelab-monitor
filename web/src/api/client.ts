import type { Command, ContainerUpdate, Host, HostPackages, MetricSeries, Summary, User } from './types'

/**
 * A failed API call. `status` 0 means the request never got an answer.
 */
export class ApiError extends Error {
  constructor(
    readonly status: number,
    message: string,
    readonly errors: Record<string, string[]> = {},
  ) {
    super(message)
  }
}

let onUnauthorized: () => void = () => {}

/** Called when the session has expired, so the app can show the login page. */
export function setUnauthorizedHandler(handler: () => void): void {
  onUnauthorized = handler
}

function csrfToken(): string | null {
  const match = /(?:^|; )XSRF-TOKEN=([^;]+)/.exec(document.cookie)
  return match?.[1] ? decodeURIComponent(match[1]) : null
}

async function request<T>(method: string, path: string, body?: unknown, redirectOn401 = true): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json' }
  if (body !== undefined) headers['Content-Type'] = 'application/json'

  if (method !== 'GET') {
    // Laravel compares this header with the session's token. The cookie is
    // readable by scripts of this origin only, which is the whole check.
    if (csrfToken() === null) await fetch('/api/v1/csrf-cookie', { credentials: 'same-origin' })
    const token = csrfToken()
    if (token !== null) headers['X-XSRF-TOKEN'] = token
  }

  let response: Response
  try {
    response = await fetch(`/api/v1${path}`, {
      method,
      headers,
      credentials: 'same-origin',
      body: body === undefined ? undefined : JSON.stringify(body),
    })
  } catch {
    throw new ApiError(0, 'The server is not reachable.')
  }

  if (response.status === 204) return undefined as T

  const payload = await response.json().catch(() => null)
  if (!response.ok) {
    if (response.status === 401 && redirectOn401) onUnauthorized()
    throw new ApiError(response.status, payload?.message ?? `Request failed (${response.status}).`, payload?.errors ?? {})
  }

  return payload.data as T
}

export const api = {
  me: () => request<User>('GET', '/me', undefined, false),
  login: (email: string, password: string) => request<User>('POST', '/login', { email, password }, false),
  logout: () => request<void>('POST', '/logout'),
  summary: () => request<Summary>('GET', '/summary'),
  hosts: () => request<Host[]>('GET', '/hosts'),
  host: (id: number) => request<Host>('GET', `/hosts/${id}`),
  metrics: (hostId: number, metric: string, from: Date, to: Date) =>
    request<MetricSeries>(
      'GET',
      `/hosts/${hostId}/metrics?${new URLSearchParams({ metric, from: from.toISOString(), to: to.toISOString() })}`,
    ),
  packages: (hostId: number) => request<HostPackages>('GET', `/hosts/${hostId}/packages`),
  containerUpdate: (id: number) => request<ContainerUpdate>('GET', `/containers/${id}/update`),
  startUpdate: (id: number) => request<Command>('POST', `/containers/${id}/update`),
  startRollback: (id: number) => request<Command>('POST', `/containers/${id}/rollback`),
  command: (id: string) => request<Command>('GET', `/commands/${id}`),
}
