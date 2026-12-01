import { onScopeDispose, ref, type Ref } from 'vue'

/** The current time as a ref that ticks, for "updated 12 s ago" labels. */
export function useNow(everyMs = 1000): Ref<number> {
  const now = ref(Date.now())
  const timer = setInterval(() => (now.value = Date.now()), everyMs)
  onScopeDispose(() => clearInterval(timer))
  return now
}

/**
 * Calls `task` now and then every `everyMs`, but not while the tab is hidden;
 * a tab that becomes visible again refreshes at once.
 */
export function usePolling(task: () => unknown, everyMs: number): void {
  const run = () => {
    if (document.visibilityState === 'visible') void task()
  }
  const timer = setInterval(run, everyMs)
  document.addEventListener('visibilitychange', run)
  onScopeDispose(() => {
    clearInterval(timer)
    document.removeEventListener('visibilitychange', run)
  })
  void task()
}
