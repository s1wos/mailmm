<script setup lang="ts">
import { computed, onScopeDispose, ref, useId } from 'vue'
import { useCopyText } from '../useCopyText'
import { PanelHttpError, panelRequestWithTimeout } from './http'
import DomainMxCheck from './DomainMxCheck.vue'
import PanelIcon from './PanelIcon.vue'

type DeliveryCheck = { recipient: string, expires_at: string, serverTime: string }

const props = defineProps<{ domain: string, domainId: number }>()
const hintId = useId()
const lifetime = new AbortController()
const check = ref<DeliveryCheck>()
const address = computed(() => check.value?.recipient)
const pending = ref(false)
const error = ref('')
const expired = ref(false)
let expiryTimer: ReturnType<typeof setTimeout>
const { textElement, state, copy, blocked } = useCopyText(() => expired.value ? null : address.value, () => props.domainId, () => true)

onScopeDispose(() => {
    lifetime.abort()
    clearTimeout(expiryTimer)
})

async function generate() {
    if (pending.value) return
    pending.value = true
    error.value = ''
    try {
        const result = await panelRequestWithTimeout<DeliveryCheck>(
            '/admin/settings/domains/' + props.domainId + '/checks', { method: 'POST', signal: lifetime.signal }, 15000,
        )
        if (lifetime.signal.aborted) return
        check.value = result
        expired.value = false
        clearTimeout(expiryTimer)
        const remaining = Date.parse(result.expires_at) - Date.parse(result.serverTime)
        expiryTimer = setTimeout(() => { expired.value = true }, Math.max(0, remaining))
    } catch (failure) {
        if (!lifetime.signal.aborted) {
            error.value = failure instanceof PanelHttpError ? failure.message : 'Не удалось получить проверочный адрес.'
        }
    } finally {
        pending.value = false
    }
}
</script>

<template>
    <details class="key-options" @toggle="($event.currentTarget as HTMLDetailsElement).open && !address && generate()">
        <summary :aria-label="'Проверить приём на ' + domain" :aria-describedby="hintId">
            <PanelIcon name="mail" />Проверить приём<PanelIcon name="chevron-down" />
        </summary>
        <div class="delivery">
            <p :id="hintId">С другого ящика отправьте письмо с уникальной темой без личных данных. В архиве сверьте тему и время получения.</p>
            <p v-if="pending" role="status">Получаем проверочный адрес…</p>
            <p v-if="error" class="error" role="alert">{{ error }}</p>
            <button v-if="error && !address" class="button secondary" type="button" @click="generate">Повторить</button>
            <template v-if="check">
                <div class="delivery-actions">
                    <code ref="textElement" aria-live="polite">{{ address }}</code>
                    <button v-if="!expired" class="button secondary" type="button" :disabled="pending" :aria-disabled="blocked || undefined" @click="copy">
                        <PanelIcon name="copy" />Скопировать
                    </button>
                    <button v-if="domain.length < 252 || expired" class="button secondary" type="button" :disabled="pending" @click="generate">
                        {{ domain.length < 252 ? 'Другой адрес' : 'Продлить' }}
                    </button>
                    <RouterLink class="text-action" :to="{ path: '/admin/archive', query: { recipient: address } }">
                        <PanelIcon name="archive" />Найти письмо в архиве
                    </RouterLink>
                </div>
                <p role="status">
                    <template v-if="state === 'copied'">Адрес скопирован</template>
                    <template v-else-if="state === 'manual'">Скопируйте выделенный адрес вручную.</template>
                </p>
                <p v-if="expired" role="status">Срок проверки истёк.</p>
                <p v-else>Адрес действует до <time :datetime="check.expires_at">{{ new Date(check.expires_at).toLocaleTimeString('ru-RU') }}</time> (30 минут).</p>
            </template>
            <DomainMxCheck :domain-id="domainId" />
        </div>
    </details>
</template>

<style scoped>
.key-options summary { padding: .25rem 0; gap: .375rem; list-style: none; font-size: .8125rem; }
.key-options summary .icon { width: 1rem; height: 1rem; stroke-width: 2px; }
.key-options[open] summary .icon:last-child { rotate: 180deg; }
.delivery {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: .625rem;
    margin-top: .625rem;
    padding: 1rem;
    background: var(--canvas);
    border-radius: 1rem;
}
.delivery p { margin: 0; font-size: .8125rem; }
.delivery .error { color: #a52f34; }
.delivery p:empty { display: none; }
.delivery code { user-select: all; font-size: .9375rem; font-weight: 600; }
.delivery-actions { display: flex; align-items: center; flex-wrap: wrap; gap: .625rem; }
.delivery-actions .text-action { margin-inline-start: auto; }
@container (width < 44rem) {
    .delivery-actions .text-action { margin-inline-start: 0; }
}
@container (width < 20rem) {
    .delivery-actions .button { width: 100%; }
}
@media (hover: hover) {
    .key-options summary:hover { text-decoration: underline; text-underline-offset: .2em; }
}
</style>
