<template>
  <div
    ref="handle"
    class="pages-workspace__resizer"
    role="separator"
    aria-orientation="vertical"
    title="Drag to resize"
    @pointerdown="start"
    @pointermove="move"
    @pointerup="stop"
    @pointercancel="stop"
    @dblclick="reset"
  ></div>
</template>

<script setup>
import { ref, onMounted } from 'vue';

/**
 * Drag handle that sets the width of the panel before it (the editor pane),
 * leaving the preview to fill the rest. The width is remembered per browser.
 */
const storageKey = 'rd-workspace-panel-width';
const minWidth = 300;
const minPreview = 320;

const handle = ref(null);
let panel = null;
let dragging = false;

function setWidth(width) {
  const max = window.innerWidth - minPreview - panel.getBoundingClientRect().left;
  panel.style.flexBasis = `${Math.round(Math.max(minWidth, Math.min(width, max)))}px`;
}

// pointer capture keeps the drag going while the cursor is over the preview iframe
function start(event) {
  panel = event.currentTarget.previousElementSibling;
  dragging = true;
  event.currentTarget.setPointerCapture(event.pointerId);
  document.body.classList.add('is-resizing-panel');
}

function move(event) {
  if (!dragging) return;
  setWidth(event.clientX - panel.getBoundingClientRect().left);
}

function stop() {
  if (!dragging) return;
  dragging = false;
  document.body.classList.remove('is-resizing-panel');
  try {
    localStorage.setItem(storageKey, parseInt(panel.style.flexBasis, 10));
  } catch (e) {}
}

function reset(event) {
  event.currentTarget.previousElementSibling.style.flexBasis = '';
  try {
    localStorage.removeItem(storageKey);
  } catch (e) {}
}

onMounted(() => {
  let saved = null;
  try {
    saved = parseInt(localStorage.getItem(storageKey), 10);
  } catch (e) {}
  panel = handle.value?.previousElementSibling;
  if (saved && panel) setWidth(saved);
});
</script>
