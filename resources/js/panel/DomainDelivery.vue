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
            <PanelIcon name="mail" />Проверить приём
        </summary>
        <div class="delivery">
            <p :id="hintId">Отправьте на этот адрес письмо с другого ящика. Укажите уникальную тему и не добавляйте личные данные. В архиве сверьте тему и время получения.</p>
            <p v-if="pending" role="status">Получаем проверочный адрес…</p>
            <p v-if="error" role="alert">{{ error }}</p>
            <button v-if="error && !address" class="button secondary" type="button" @click="generate">Повторить</button>
            <template v-if="check">
                <code ref="textElement" aria-live="polite">{{ address }}</code>
                <p v-if="expired" role="status">Срок проверки истёк.</p>
                <p v-else>Проверка действует 30 минут, до <time :datetime="check.expires_at">{{ new Date(check.expires_at).toLocaleTimeString('ru-RU') }}</time>.</p>
                <div class="delivery-actions">
                    <button v-if="!expired" class="button secondary" type="button" :disabled="pending" :aria-disabled="blocked || undefined" @click="copy">Скопировать</button>
                    <button v-if="domain.length < 252 || expired" class="button secondary" type="button" :disabled="pending" @click="generate">
                        {{ domain.length < 252 ? 'Другой адрес' : 'Продлить' }}
                    </button>
                    <RouterLink class="text-action" :to="{ path: '/admin/archive', query: { recipient: address } }">
                        Найти письмо в архиве
                    </RouterLink>
                </div>
                <p role="status">
                    <template v-if="state === 'copied'">Адрес скопирован</template>
                    <template v-else-if="state === 'manual'">Скопируйте выделенный адрес вручную.</template>
                </p>
            </template>
            <DomainMxCheck :domain-id="domainId" />
        </div>
    </details>
</template>

<style scoped>
.delivery { display: grid; grid-template-columns: minmax(0, 1fr); gap: .6rem; padding: .8rem; background: var(--canvas); border-radius: .65rem; }
.delivery p { margin: 0; }
.delivery p:empty { display: none; }
.delivery code { user-select: all; }
.delivery-actions { display: flex; align-items: center; flex-wrap: wrap; gap: .55rem; }
</style>
