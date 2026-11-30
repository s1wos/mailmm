<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue'
import type { MailFolder } from '../model/types'
import { panelRequest } from '../panel/http'

const props = defineProps<{
    id: number
    folder: MailFolder
    revision: number
    buttonClass: string
    refresh: () => Promise<boolean>
}>()
const pending = ref(false)
const notice = ref('')
const needsRefresh = ref(false)
const lifetime = new AbortController()
onBeforeUnmount(() => lifetime.abort())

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
    <div class="folder-action">
        <button type="button" :class="buttonClass" :disabled="pending" :aria-busy="pending" @click="submit">
            {{ needsRefresh ? 'Проверить папку ещё раз' : folder === 'trash' ? 'Восстановить' : 'В корзину' }}
        </button>
        <p v-if="notice" role="status">{{ notice }}</p>
    </div>
</template>

<style scoped>
.folder-action { margin-block: .75rem; }
.folder-action p { margin-block: .5rem; }
</style>
