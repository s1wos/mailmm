<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue'
import { PanelHttpError, panelRequestWithTimeout } from './http'
import PanelIcon from './PanelIcon.vue'

const props = defineProps<{ domainId: number }>()
const messages = {
    matched: 'Сервер MailMM найден среди MX-записей.',
    different: 'Среди MX-записей нет сервера MailMM. Проверьте имя сервера в настройках DNS.',
    missing: 'MX-записи не найдены. После изменения DNS повторите проверку позже.',
    null_mx: 'Домен не принимает почту. В DNS указан Null MX.',
    invalid: 'Некорректная запись Null MX. Проверьте настройки DNS.',
}
type MxResult = { status: keyof typeof messages, records: { priority: number, target: string }[] }
const pending = ref(false)
const result = ref<MxResult | null>(null)
const error = ref('')
const lifetime = new AbortController()
onBeforeUnmount(() => lifetime.abort())

async function check() {
    if (pending.value) return
    pending.value = true
    result.value = null
    error.value = ''
    try {
        result.value = await panelRequestWithTimeout<MxResult>(
            '/admin/settings/domains/' + props.domainId + '/mx',
            { method: 'POST', signal: lifetime.signal },
            10_000,
        )
    } catch (cause) {
        error.value = cause instanceof PanelHttpError && cause.status < 500
            ? cause.message
            : 'Не удалось проверить MX. Повторите попытку позже.'
    } finally {
        pending.value = false
    }
}
</script>

<template>
    <div class="mx-check">
        <button class="button secondary" type="button" :disabled="pending" @click="check">
            <PanelIcon name="globe" />
            {{ pending ? 'Проверяем MX…' : 'Проверить MX' }}
        </button>
        <div role="status">
            <p v-if="error" class="error">{{ error }}</p>
            <template v-if="result">
                <p class="mx-result" :class="{ matched: result.status === 'matched' }">
                    <PanelIcon :name="result.status === 'matched' ? 'check' : 'triangle-alert'" />{{ messages[result.status] }}
                </p>
                <p>Проверка MX не подтверждает доставку письма.</p>
                <div v-if="result.records.length" class="records">
                    <p>Приоритет и сервер</p>
                    <code v-for="(record, index) in result.records" :key="index">{{ record.priority }} {{ record.target }}</code>
                </div>
            </template>
        </div>
    </div>
</template>

<style scoped>
.mx-check { display: flex; flex-wrap: wrap; gap: .75rem 1rem; align-items: start; padding-top: .875rem; border-top: 1px solid var(--line); }
.mx-check > div { flex: 1 1 22rem; }
.mx-check p { margin: 0; font-size: .8125rem; }
.mx-check .error { color: #a52f34; }
.mx-check .mx-result { display: flex; gap: .375rem; font-weight: 600; color: var(--ink); }
.mx-check .matched { color: #265f43; }
.mx-result .icon { margin-top: .125rem; width: 1rem; height: 1rem; stroke-width: 2px; }
.records { margin-top: .625rem; }
.records code { display: block; overflow-wrap: anywhere; user-select: all; }
</style>
