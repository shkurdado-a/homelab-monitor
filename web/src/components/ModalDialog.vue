<script setup lang="ts">
import { onMounted, onUnmounted, ref, useId } from 'vue'

// Built on the native <dialog>: showModal() gives it the dialog role, moves
// focus inside and keeps it there, and closes on Escape.
defineProps<{ title: string; subtitle?: string }>()
const emit = defineEmits<{ close: [] }>()

const dialog = ref<HTMLDialogElement | null>(null)
const titleId = useId()
let pressed: EventTarget | null = null
let opener: Element | null = null
let pageOverflow = ''

onMounted(() => {
  opener = document.activeElement
  pageOverflow = document.documentElement.style.overflow
  // The page behind is inert but would still scroll under the backdrop.
  document.documentElement.style.overflow = 'hidden'
  dialog.value?.showModal()
})
onUnmounted(() => {
  document.documentElement.style.overflow = pageOverflow
  // The browser returns focus only after close(); a parent may also just
  // remove the dialog.
  if (opener instanceof HTMLElement) opener.focus()
})

// The panel covers the whole dialog box, so a click that lands on the
// <dialog> itself is a click on the backdrop. The press must start there too:
// selecting text and releasing outside is not a request to close.
function onPress(event: MouseEvent): void {
  pressed = event.target
}
function onClick(event: MouseEvent): void {
  if (event.target === dialog.value && pressed === dialog.value) dialog.value?.close()
}
</script>

<template>
  <Teleport to="body">
    <dialog ref="dialog" class="modal" aria-modal="true" :aria-labelledby="titleId" @mousedown="onPress" @click="onClick" @close="emit('close')">
      <div class="panel">
        <header>
          <div class="titles">
            <h2 :id="titleId">{{ title }}</h2>
            <p v-if="subtitle" class="mono muted subtitle">{{ subtitle }}</p>
          </div>
          <button type="button" class="x" aria-label="Close" @click="dialog?.close()">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
              <path d="M6 6l12 12 M18 6L6 18" />
            </svg>
          </button>
        </header>
        <div class="body"><slot /></div>
        <footer v-if="$slots.footer"><slot name="footer" /></footer>
      </div>
    </dialog>
  </Teleport>
</template>

<style scoped>
.modal {
  width: min(720px, calc(100vw - 24px));
  max-height: calc(100dvh - 24px);
  padding: 0;
  background: var(--surface);
  color: var(--text);
  border: 1px solid var(--border-strong);
  border-radius: 12px;
  overflow: hidden;
}
.modal[open] {
  display: flex;
}
.modal::backdrop {
  background: rgb(0 0 0 / 0.6);
}
.panel {
  flex: 1 1 auto;
  min-width: 0;
  min-height: 0;
  display: flex;
  flex-direction: column;
}
header,
footer {
  flex: none;
  padding: 16px 20px;
}
header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  border-bottom: 1px solid var(--border);
}
footer {
  border-top: 1px solid var(--border);
}
.titles {
  min-width: 0;
}
h2 {
  font-size: 18px;
  font-weight: 600;
  overflow-wrap: anywhere;
}
.subtitle {
  margin-top: 2px;
  font-size: 12px;
  overflow-wrap: anywhere;
}
.x {
  flex: none;
  width: 32px;
  height: 32px;
  display: flex;
  align-items: center;
  justify-content: center;
  background: transparent;
  color: var(--muted);
  border: 1px solid var(--border-strong);
  border-radius: 8px;
  cursor: pointer;
}
.x:hover {
  color: var(--text);
  border-color: var(--border-active);
}
.body {
  flex: 1 1 auto;
  min-height: 0;
  overflow-y: auto;
  padding: 20px;
  display: flex;
  flex-direction: column;
  gap: 20px;
}
@media (max-width: 640px) {
  header,
  footer,
  .body {
    padding: 14px 16px;
  }
}
</style>
