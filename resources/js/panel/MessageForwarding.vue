<script setup lang="ts">
import { computed, inject, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import type { ForwardAvailability } from '../model/types'
import { panelDomainsKey } from './domainVisibility'
import { describeForwardError, manualForwardBlockMessage, newForwardId, readPendingForward, savePendingForward } from './forwarding'
import { formatTimestamp } from './format'
import { PanelHttpError, panelRequestWithTimeout } from './http'
import PanelAddress from './PanelAddress.vue'
import type { MailForward } from './types'

const props = defineProps<{
    userId: number, messageId: number, availability: ForwardAvailability, initialForwards: MailForward[], readStartedAt: number,
}>()
const route = useRoute()
const hasDomainToggle = inject(panelDomainsKey, null) !== null
const path = '/admin/messages/' + props.messageId + '/forwards'
const labels: Record<MailForward['status'], string> = {
    queued: 'В очереди', preparing: 'Подготовка письма', submitting: 'Идёт передача',
    accepted: 'Передано почтовому серверу', failed: 'Ошибка отправки', unknown: 'Результат отправки неизвестен',
    cancelled: 'Отменено', bounced: 'Письмо вернулось',
}
type HistoryEntry = MailForward & { postedAt?: number }
const forwards = ref<HistoryEntry[]>([...props.initialForwards])
const draft = ref<ReturnType<typeof readPendingForward>>(null)
const expanded = ref(false)
const pending = ref(false)
const denied = ref(false)
const rejected = ref<{ at: number, message: string }>()
const blockMessage = computed(() => {
    if (rejected.value && props.readStartedAt <= rejected.value.at) return rejected.value.message
    return props.availability.available ? undefined : manualForwardBlockMessage(props.availability.reason)
})
// A saved request may already have succeeded while its response was lost.
const canSubmit = computed(() => !!draft.value || (props.availability.available && !blockMessage.value))
const to = ref('')
const error = ref('')
const pollError = ref('')
const input = ref<HTMLInputElement>()
const trigger = ref<HTMLButtonElement>()
const lifetime = new AbortController()
let timer: ReturnType<typeof setTimeout> | undefined
let polling = false
let fastPollUntil = 0

function latest(incoming: MailForward, current?: MailForward): MailForward {
    return current && current.updated_at > incoming.updated_at ? current : incoming
}

function recentHistory(rows: HistoryEntry[]) {
    return rows.sort((a, b) => b.created_at.localeCompare(a.created_at) || b.id.localeCompare(a.id)).slice(0, 10)
}

watch(() => props.initialForwards, history => {
    if (denied.value) return
    // A page read can finish after a POST while still missing the new operation.
    const local = forwards.value.filter(row => row.postedAt !== undefined && row.postedAt >= props.readStartedAt
        && !history.some(item => item.id === row.id))
    const refreshed = history.map(row => latest(row, forwards.value.find(item => item.id === row.id)))
    forwards.value = recentHistory([...local, ...refreshed])
    pollError.value = ''
    schedulePoll()
})

function setDraft(value: typeof draft.value) {
    draft.value = value
    savePendingForward(props.userId, props.messageId, value)
}

async function open() {
    expanded.value = true
    await nextTick()
    input.value?.focus()
}

async function close() {
    expanded.value = false
    error.value = ''
    to.value = ''
    await nextTick()
    trigger.value?.focus({ preventScroll: true })
}

function accessLost(cause: unknown) {
    if (!(cause instanceof PanelHttpError) || ![401, 403, 404, 409, 419].includes(cause.status)) return false
    denied.value = true
    forwards.value = []
    error.value = cause.message
    return true
}

async function send() {
    if (pending.value || denied.value || !canSubmit.value) return
    const target = draft.value?.to ?? to.value.trim()
    if (!target) return
    pending.value = true
    error.value = ''
    try {
        const payload = draft.value ?? { to: target, request_id: newForwardId() }
        setDraft(payload)
        const { forward } = await panelRequestWithTimeout<{ forward: MailForward }>(path, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Panel-User': String(props.userId) },
            body: JSON.stringify(payload),
            signal: lifetime.signal,
        }, 20_000)
        if (lifetime.signal.aborted || denied.value) return
        setDraft(null)
        const entry = latest(forward, forwards.value.find(item => item.id === forward.id))
        forwards.value = recentHistory([{ ...entry, postedAt: performance.now() }, ...forwards.value.filter(item => item.id !== forward.id)])
        await close()
        fastPollUntil = Date.now() + 2_000
        void refreshStatuses()
    } catch (cause) {
        if (lifetime.signal.aborted || accessLost(cause)) return
        if (cause instanceof PanelHttpError && cause.status < 500) {
            setDraft(null)
            const message = manualForwardBlockMessage(cause.code)
            if (message) {
                rejected.value = { at: performance.now(), message }
                return
            }
            error.value = Object.values(cause.errors)[0]?.[0] ?? (cause.code ? describeForwardError(cause.code) : cause.message)
        } else error.value = 'Ответ сервера не получен. Повторите запрос, чтобы узнать результат отправки.'
    } finally {
        pending.value = false
    }
}

function pendingOperations() {
    return forwards.value.filter(item => ['queued', 'preparing', 'submitting'].includes(item.status))
}
function schedulePoll() {
    clearTimeout(timer)
    if (!lifetime.signal.aborted && !denied.value && !globalThis.document?.hidden && pendingOperations().length) {
        timer = setTimeout(refreshStatuses, Date.now() < fastPollUntil ? 500 : 5_000)
    }
}
async function refreshStatuses() {
    if (polling || denied.value || globalThis.document?.hidden || lifetime.signal.aborted) return
    clearTimeout(timer)
    const ids = new Set(pendingOperations().slice(0, 10).map(item => item.id))
    if (!ids.size) return
    const history = props.initialForwards
    const query = new URLSearchParams()
    for (const id of ids) query.append('ids[]', id)
    polling = true
    pollError.value = ''
    try {
        const result = await panelRequestWithTimeout<{ forwards: MailForward[] }>(path + '?' + query, {
            headers: { 'X-Panel-User': String(props.userId) },
            signal: lifetime.signal,
        }, 15_000)
        if (lifetime.signal.aborted || denied.value) return
        const updated = new Map(result.forwards.map(item => [item.id, item]))
        forwards.value = forwards.value.flatMap(item => {
            if (!ids.has(item.id)) return [item]
            const row = updated.get(item.id)
            if (history !== props.initialForwards && (!row || !(row.updated_at > item.updated_at))) return [item]
            return row ? [{ ...latest(row, item), postedAt: item.postedAt }] : []
        })
    } catch (cause) {
        if (!lifetime.signal.aborted && !accessLost(cause) && history === props.initialForwards) {
            pollError.value = 'Не удалось обновить статус. Проверим ещё раз.'
        }
    } finally {
        polling = false
        schedulePoll()
    }
}

watch(() => route.hash, hash => {
    if (hash === '#forward' && canSubmit.value && !denied.value) void open()
})
onMounted(() => {
    const saved = readPendingForward(props.userId, props.messageId)
    if (saved && forwards.value.some(item => item.request_id === saved.request_id)) setDraft(null)
    else if (saved) {
        draft.value = saved
        to.value = saved.to
        error.value = 'Ответ на предыдущий запрос не получен. Повторите его, чтобы узнать результат.'
    }
    if (canSubmit.value && (draft.value || route.hash === '#forward')) void open()
    schedulePoll()
    globalThis.document?.addEventListener('visibilitychange', schedulePoll)
})
onBeforeUnmount(() => {
    clearTimeout(timer)
    lifetime.abort()
    globalThis.document?.removeEventListener('visibilitychange', schedulePoll)
})
</script>

<template>
    <section class="message-forward" aria-label="Пересылка письма">
        <template v-if="!denied">
            <p v-if="blockMessage" class="hint">{{ blockMessage }}</p>
            <template v-if="canSubmit">
                <button v-if="!expanded" id="forward" ref="trigger" class="button secondary" type="button" aria-expanded="false" @click="open">Переслать</button>
                <form v-else class="stack-form" method="post" :action="path" @submit.prevent="send">
                    <div>
                        <label for="forward">Кому</label>
                        <input id="forward" ref="input" v-model="to" name="to" type="text" inputmode="email" required maxlength="254" autocomplete="off" autocapitalize="none" spellcheck="false"
                            :readonly="pending || !!draft" aria-describedby="forward-contents">
                        <p id="forward-contents" class="hint">
                            <template v-if="availability.content === 'archive'">Перешлём текст письма и сохранённые вложения с адреса MailMM. Если адрес автора сохранился, получатель увидит его в письме и сможет ответить автору. Оформление сохраним, если в архиве есть HTML-версия.</template>
                            <template v-else>В поле «От кого» получатель увидит адрес исходного отправителя. Перешлём письмо с его оформлением, изображениями и вложениями. Если оригинал недоступен или в нём нет корректного адреса отправителя, копия придёт с адреса MailMM.</template>
                        </p>
                    </div>
                    <div class="forward-actions">
                        <button class="button primary" type="submit" :disabled="pending">
                            {{ pending ? 'Отправляем…' : draft ? 'Повторить запрос' : 'Отправить' }}
                        </button>
                        <button v-if="!draft" class="button secondary" type="button" :disabled="pending" @click="close">Отменить</button>
                    </div>
                </form>
            </template>
        </template>
        <p v-if="error" class="error" role="alert">{{ error }}</p>
        <div role="status" aria-live="polite">
            <ul v-if="forwards.length" class="forward-history" aria-label="Последние пересылки">
                <li v-for="item in forwards" :key="item.id">
                    <strong>{{ labels[item.status] }}</strong>
                    <span>
                        {{ item.mode === 'auto' ? 'Автопересылка' : 'Ручная пересылка' }} ·
                        <PanelAddress v-if="hasDomainToggle" :address="item.destination" />
                        <template v-else>{{ item.destination }}</template>
                    </span>
                    <time :datetime="item.created_at">{{ formatTimestamp(item.created_at) }} UTC</time>
                    <span v-if="item.error_code">{{ describeForwardError(item.error_code) }}</span>
                    <span v-if="item.status === 'unknown'">Письмо могло дойти. Уточните у получателя перед повторной отправкой.</span>
                </li>
            </ul>
            <p v-if="pollError" class="hint">{{ pollError }}</p>
        </div>
    </section>
</template>

<style scoped>
.message-forward { border-top: 1px solid var(--line); margin-top: 1.5rem; padding-top: 1rem; }
.stack-form { margin-top: 0; }
.forward-actions { display: flex; flex-wrap: wrap; gap: .65rem; }
.forward-history { padding: 0; list-style: none; margin-top: 1rem; }
.forward-history li { display: grid; gap: .2rem; margin-top: .7rem; font-size: .85rem; overflow-wrap: anywhere; }
.forward-history time { font-size: .76rem; color: var(--muted); }
</style>
