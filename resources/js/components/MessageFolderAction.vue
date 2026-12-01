<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref } from 'vue'
import { LoaderCircle, RefreshCw } from '@lucide/vue'
import { MoveToInbox, TrashCan } from './folderIcons'
import type { MailFolder } from '../model/types'
import { panelRequest } from '../panel/http'

const props = defineProps<{
    id: number
    folder: MailFolder
    revision: number
    buttonClass?: string
    compact?: boolean
    subject?: string | null
    refresh: () => Promise<boolean>
}>()
const pending = ref(false)
const notice = ref('')
const needsRefresh = ref(false)
const button = ref<HTMLButtonElement>()
const label = computed(() => needsRefresh.value ? 'Проверить папку ещё раз' : props.folder === 'trash' ? 'Вернуть во входящие' : 'В корзину')
const glyph = computed(() => {
    if (pending.value) return LoaderCircle
    if (needsRefresh.value) return RefreshCw
    return props.folder === 'trash' ? MoveToInbox : TrashCan
})
const lifetime = new AbortController()
onBeforeUnmount(() => {
    lifetime.abort()
    if (!props.compact || !button.value || document.activeElement !== button.value) return
    const row = button.value.closest('li')
    if (!row) return
    const adjacent = [row.nextElementSibling, row.previousElementSibling]
    const heading = row.closest('section')?.querySelector<HTMLElement>('h2[tabindex="-1"]')
    void nextTick(() => {
        if (document.activeElement !== document.body || !heading?.isConnected) return
        const nextRow = adjacent.find(item => item?.isConnected)
        const target = nextRow?.querySelector<HTMLElement>('a[href], button') ?? heading
        target.focus()
    })
})

async function submit() {
    if (pending.value) return
    pending.value = true
    notice.value = ''
    const original = props.folder
    let failed = false
    try {
        if (!needsRefresh.value) {
            try {
                await panelRequest('/api/messages/' + props.id + '/trash', {
                    method: original === 'inbox' ? 'PUT' : 'DELETE',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ expected_reset_revision: props.revision }),
                    signal: AbortSignal.any([lifetime.signal, AbortSignal.timeout(15000)]),
                })
            } catch { failed = true }
        }
        if (lifetime.signal.aborted) return
        needsRefresh.value = !await props.refresh().catch(() => false)
        if (needsRefresh.value) notice.value = 'Не удалось проверить папку письма.'
        else if (failed && props.folder === original) notice.value = 'Письмо осталось в этой папке. Можно повторить действие.'
    } finally {
        pending.value = false
    }
}
</script>

<template>
    <div class="folder-action" :class="{ compact }">
        <button ref="button" type="button" :class="compact ? 'folder-icon' : buttonClass" :disabled="pending && !compact"
            :aria-disabled="pending || undefined" :aria-busy="pending" :title="compact ? label : undefined"
            :aria-label="compact ? label + ' — ' + (subject || 'Без темы') : undefined" @click="submit">
            <component :is="glyph" class="folder-glyph" :size="16" non-scaling-stroke aria-hidden="true" focusable="false" />
            <template v-if="!compact">{{ label }}</template>
        </button>
        <p v-if="notice" role="status">{{ notice }}</p>
    </div>
</template>

<style scoped>
.folder-action { margin-block: .75rem; }
.folder-action p { margin-block: .5rem; }
.folder-action.compact { display: contents; }
.compact p { grid-column: 1 / -1; margin-inline: .75rem; }
.folder-icon {
    display: grid;
    place-items: center;
    align-self: center;
    width: var(--folder-action-size);
    height: var(--folder-action-size);
    padding: 0;
    border: 0;
    background: transparent;
    color: var(--mm-muted);
    cursor: pointer;
}
.folder-glyph { width: 16px; height: 16px; stroke-width: 1.5; }
.folder-icon:active { color: var(--mm-ink); }
.folder-icon:focus-visible { outline: 2px solid var(--mm-focus); outline-offset: -2px; border-radius: 4px; }
.folder-icon[aria-busy="true"] { cursor: progress; }
@media (hover: hover) {
    .folder-icon:hover { color: var(--mm-ink); }
}
@media (hover: hover) and (not (any-pointer: coarse)) {
    .folder-icon { opacity: 0; }
    li:hover .folder-icon, li:focus-within .folder-icon, .folder-icon[aria-busy="true"] { opacity: 1; }
}
@media (prefers-reduced-motion: no-preference) {
    button[aria-busy="true"] .folder-glyph { animation: folder-busy 1s linear infinite; }
    @keyframes folder-busy { to { transform: rotate(1turn); } }
}
</style>
