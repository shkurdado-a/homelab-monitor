// A generic icon per kind of software, picked from the image name. Product
// logos are trademarks of their owners and are deliberately not bundled.

interface Kind {
  /** SVG path data on a 24 x 24 grid, drawn as a stroke. */
  path: string
  background: string
  color: string
}

const DATA = { background: '#241B3A', color: '#B69CFF' }
const OBSERVE = { background: '#331A2B', color: '#F38BC9' }
const HOME = { background: '#0F2A29', color: '#4FD1C5' }
const OWN = { background: '#15263F', color: '#8DBBFF' }
const PLAIN = { background: '#1F242E', color: '#C6CBD3' }

const PATHS = {
  database: 'M4 6a8 3 0 1 0 16 0a8 3 0 1 0 -16 0 M4 6v12c0 1.7 3.6 3 8 3s8-1.3 8-3V6 M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3',
  columns: 'M5 4v16 M10 4v16 M15 4v16 M20 9v6',
  bolt: 'M13 2L4 14h7l-1 8 9-12h-7z',
  queue: 'M3 8h4v8H3z M10 8h4v8h-4z M17 12h4 M19 10l2 2-2 2',
  chart: 'M4 20h16 M7 16v-4 M12 16V8 M17 16V5',
  pulse: 'M3 12h4l2-6 4 12 2-6h6',
  home: 'M3 11l9-7 9 7 M5 10v10h14V10 M10 20v-6h4v6',
  server: 'M4 4h16v7H4z M4 13h16v7H4z M8 7.5h1 M8 16.5h1',
  bell: 'M6 16v-5a6 6 0 0 1 12 0v5l2 2H4z M10 21h4',
  box: 'M3 7l9-4 9 4v10l-9 4-9-4z M3 7l9 4 9-4 M12 11v10',
}

const RULES: [RegExp, Kind][] = [
  [/clickhouse/, { path: PATHS.columns, ...DATA }],
  [/postgres|mysql|mariadb|mongo|influx/, { path: PATHS.database, ...DATA }],
  [/redis|valkey|memcached/, { path: PATHS.bolt, ...DATA }],
  [/rabbitmq|mosquitto|kafka|nats/, { path: PATHS.queue, ...DATA }],
  [/grafana|prometheus|cadvisor/, { path: PATHS.chart, ...OBSERVE }],
  [/exporter|uptime|agent/, { path: PATHS.pulse, ...OBSERVE }],
  [/home-?assistant|zigbee|esphome|hass/, { path: PATHS.home, ...HOME }],
  [/notifier|alert/, { path: PATHS.bell, ...OWN }],
  [/nginx|traefik|caddy|proxy|api|web|horizon|scheduler|relay/, { path: PATHS.server, ...OWN }],
]

const FALLBACK: Kind = { path: PATHS.box, ...PLAIN }

export function iconFor(name: string, image: string): Kind {
  const haystack = `${image} ${name}`.toLowerCase()
  return RULES.find(([pattern]) => pattern.test(haystack))?.[1] ?? FALLBACK
}
