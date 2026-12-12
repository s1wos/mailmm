<script setup lang="ts" generic="T extends string">
import { computed, nextTick, ref, watch } from 'vue'
import { addressText as labels } from '../i18n/address'

defineOptions({ inheritAttrs: false })
const props = defineProps<{
    id: string
    options: { value: T, label: string, disabled?: boolean }[]
    placeholder?: string
    disabled?: boolean
}>()
const value = defineModel<T>({ required: true })
const control = ref<HTMLSelectElement>()
const menu = ref<HTMLElement>()
const open = ref(false)
const pointerChoice = ref(false)
const active = ref(-1)
const selected = computed(() => props.options.findIndex(item => item.value === value.value))
const current = computed(() => active.value < 0 ? selected.value : active.value)
let prefix = ''
let lastKey = 0

defineExpose({ focus: () => control.value?.focus() })

// Keep the list over the control, inside both the viewport and the scrollable dialog.
function position() {
    const list = menu.value
    if (!list || !control.value) return
    const box = control.value.getBoundingClientRect()
    const dialog = list.closest('dialog')?.getBoundingClientRect()
    const down = Math.min(window.innerHeight, dialog?.bottom ?? Infinity) - box.top - 10
    const up = box.bottom - Math.max(0, dialog?.top ?? 0) - 10
    const above = down < list.scrollHeight + 2 && up > down
    list.classList.toggle('above', above)
    list.style.setProperty('--available', Math.max(box.height, above ? up : down) + 'px')
}

function reveal() {
    const list = menu.value
    const row = list?.children[current.value] as HTMLElement | undefined
    if (!list || !row) return
    if (row.offsetTop < list.scrollTop) list.scrollTop = row.offsetTop - 5
    else if (row.offsetTop + row.offsetHeight > list.scrollTop + list.clientHeight) {
        list.scrollTop = row.offsetTop + row.offsetHeight - list.clientHeight + 5
    }
}

watch(open, (visible, _, cleanup) => {
    if (!visible) return
    position()
    menu.value?.focus({ preventScroll: true })
    reveal()
    const outside = (e: Event) => {
        if (!menu.value?.contains(e.target as Node)) open.value = false
    }
    document.addEventListener('pointerdown', outside)
    document.addEventListener('scroll', position, true)
    window.addEventListener('resize', position)
    cleanup(() => {
        document.removeEventListener('pointerdown', outside)
        document.removeEventListener('scroll', position, true)
        window.removeEventListener('resize', position)
    })
}, { flush: 'post' })

watch([() => props.options, () => props.disabled], () => { open.value = false })

function show(keyboard = false) {
    if (props.disabled || !props.options.length) return
    prefix = ''
    active.value = keyboard ? selected.value : -1
    open.value = true
    if (selected.value < 0) move(0, 1)
}

function close() {
    open.value = false
    nextTick(() => control.value?.focus({ preventScroll: true }))
}

function choose(index: number, pointer = false) {
    const option = props.options[index]
    if (!option || option.disabled) return
    value.value = option.value
    pointerChoice.value = pointer
    close()
}

function move(start: number, step: number) {
    for (let i = start; i >= 0 && i < props.options.length; i += step) {
        if (props.options[i].disabled) continue
        active.value = i
        nextTick(reveal)
        break
    }
}

function keydown(event: KeyboardEvent) {
    pointerChoice.value = false
    if (event.isComposing || event.ctrlKey || event.metaKey) return
    const key = event.key
    if (key === 'Escape' && open.value) close()
    else if (key === 'Enter' || key === ' ') {
        if (open.value) choose(current.value)
        else show(true)
    } else if (['ArrowUp', 'ArrowDown', 'Home', 'End'].includes(key)) {
        const wasOpen = open.value
        if (!wasOpen) show(true)
        if (key === 'Home') move(0, 1)
        else if (key === 'End') move(props.options.length - 1, -1)
        else if (wasOpen) {
            const step = key === 'ArrowDown' ? 1 : -1
            move(current.value + step, step)
        }
    } else if (open.value && key.length === 1 && !event.altKey) {
        if (event.timeStamp - lastKey > 600) prefix = ''
        lastKey = event.timeStamp
        prefix += key.toLowerCase()
        const match = props.options.findIndex(item => !item.disabled && item.label.toLowerCase().startsWith(prefix))
        if (match >= 0) move(match, 1)
    } else return
    event.preventDefault()
    event.stopPropagation()
}
</script>

<template>
    <div class="mm-select" :class="{ 'is-open': open }" @keydown="keydown">
        <select :id="id" ref="control" v-model="value" v-bind="$attrs" :disabled="disabled" :class="{ 'pointer-choice': pointerChoice }"
            :aria-expanded="open" :aria-controls="open ? id + '-list' : undefined"
            @blur="pointerChoice = false" @mousedown.prevent @click.prevent="show()">
            <option v-if="placeholder && !value" disabled value="">{{ placeholder }}</option>
            <option v-for="item in options" :key="item.value" :value="item.value" :disabled="item.disabled">{{ item.label }}</option>
        </select>
        <span v-if="!open && !disabled" aria-hidden="true">{{ labels.editChoice }}</span>
        <div v-if="open" :id="id + '-list'" ref="menu" class="mm-select-list" role="listbox"
            :aria-labelledby="id + '-label'" :aria-activedescendant="current >= 0 ? id + '-' + current : undefined"
            tabindex="-1" @blur="open = false" @mousedown.prevent>
            <div v-for="(item, i) in options" :id="id + '-' + i" :key="item.value"
                role="option" :aria-selected="item.value === value" :aria-disabled="item.disabled || undefined"
                :class="{ active: active === i }" @click="choose(i, $event.detail > 0)">{{ item.label }}</div>
        </div>
    </div>
</template>

<style>
.mm-select {
    position: relative; min-width: 0; display: grid; align-items: center; grid-template-columns: minmax(0, 1fr);
    color: #34435e; font: 425 .875rem/1.4 var(--mm-font);
}
.mm-select > select, .mm-select > span { grid-area: 1 / 1; }
.mm-select > select {
    appearance: none; width: 100%; min-width: 0; min-height: 44px; padding: 9px 14px; padding-inline-end: 6.25rem;
    font: inherit; font-weight: 490; color: inherit; background: var(--mm-surface); cursor: pointer;
    border: 1px solid transparent; border-radius: 11px; text-overflow: ellipsis; -webkit-tap-highlight-color: transparent;
    box-shadow: 0 0 0 1px rgb(42 66 102 / .09), 0 1px 3px rgb(49 72 111 / .06), 0 4px 10px rgb(41 66 112 / .04);
}
.mm-select > span {
    justify-self: end; margin-inline-end: 15px; color: #5946d4; font-size: .8125rem; font-weight: 555;
    pointer-events: none; user-select: none;
}
.mm-select > select:disabled {
    cursor: not-allowed; opacity: 1; padding-inline-end: 14px; color: var(--mm-muted); background: var(--mm-canvas);
}
.mm-select > select:focus-visible:not(.pointer-choice), .mm-select-list .active { outline: 2px solid #166298; outline-offset: 2px; }
.mm-select > select:enabled:focus-visible { border-color: transparent; }
.mm-select.is-open > select { visibility: hidden; }
.mm-select-list {
    position: absolute; inset-inline: 0; top: 0; z-index: 3; max-height: min(16rem, 50dvh, var(--available, 100dvh));
    overflow-y: auto; overscroll-behavior: contain; padding: 5px; background: var(--mm-surface);
    border: 1px solid transparent; border-radius: 14px; outline: none;
    box-shadow: 0 0 0 1px rgb(40 64 112 / .065), 0 2px 5px rgb(32 58 99 / .055), 0 10px 26px rgb(37 58 106 / .09);
}
.mm-select-list.above { top: auto; bottom: 0; }
.mm-select-list [role=option] {
    display: flex; align-items: center; min-height: var(--mm-option-height, 50px); padding: 7px 10px; border-radius: 8px;
    overflow-wrap: anywhere; cursor: pointer; -webkit-tap-highlight-color: transparent;
}
.mm-select-list [aria-selected=true] { color: var(--mm-focus); background: var(--mm-primary-soft); font-weight: 620; }
.mm-select-list [aria-disabled=true] { color: var(--mm-muted); background: var(--mm-canvas); cursor: not-allowed; }
.mm-select-list .active { outline-offset: -2px; }
@media (hover: hover) {
    .mm-select-list [aria-selected=false]:not([aria-disabled]):hover, .mm-select > select:enabled:hover { background: var(--mm-canvas); }
    .mm-select > select:hover + span { text-decoration: underline; text-underline-offset: 3px; }
}
@media (forced-colors: active) {
    .mm-select > select, .mm-select-list { border-color: ButtonText; }
    .mm-select-list [aria-selected=true] { outline: 2px solid Highlight; outline-offset: -2px; }
    .mm-select-list .active { outline-style: dashed; }
}
</style>
