<script setup lang="ts">
import { ref } from 'vue'
import { useCopyText } from '../useCopyText'
import PanelIcon from './PanelIcon.vue'

const props = defineProps<{ mxHost: string }>()
const expanded = ref(false)
const { textElement, state, copy, blocked } = useCopyText(() => props.mxHost, () => props.mxHost, () => true)
</script>

<template>
    <div class="domain-setup">
        <div class="mx-target">
            <span>Направьте MX-запись на</span>
            <button class="copy-host" type="button" :aria-disabled="blocked || undefined" :aria-label="'Скопировать MX-сервер ' + mxHost" @click="copy">
                <code ref="textElement">{{ mxHost }}</code>
                <PanelIcon :name="state === 'copied' ? 'check' : 'copy'" />
            </button>
            <span aria-live="polite">
                <template v-if="state === 'copied'">Скопировано</template>
                <template v-else-if="state === 'manual'">Скопируйте выделенное имя вручную.</template>
            </span>
        </div>
        <button class="text-action" type="button" :aria-expanded="expanded" aria-controls="domain-instructions" @click="expanded = !expanded">
            <PanelIcon name="circle-help" />Как настроить домен<PanelIcon name="chevron-down" />
        </button>
        <div v-show="expanded" id="domain-instructions" class="instructions">
            <p><strong>Приём почты</strong>После настройки MX-записи добавьте домен. Нажмите «Проверить приём», отправьте тестовое письмо и найдите его в архиве.</p>
            <p><strong>Выдача адресов</strong>Новый домен только принимает почту. Для временных адресов включите выдачу в строке домена. Постоянные ящики можно создавать в обоих режимах.</p>
            <p><strong>Неизвестные адреса</strong>По умолчанию сервер отклоняет письма, если ящик не создан, закрыт или срок его действия истёк. Выключите переключатель, чтобы сохранять такие письма в архиве. Почта для <code>postmaster</code> и действующих проверочных адресов принимается всегда.</p>
        </div>
    </div>
</template>

<style scoped>
.domain-setup { display: grid; align-items: center; margin-top: .375rem; font-size: .8125rem; color: var(--muted); }
.mx-target, .copy-host { display: flex; align-items: center; gap: .375rem; }
.mx-target { flex-wrap: wrap; row-gap: 0; }
.copy-host {
    min-width: 0;
    padding: .375rem;
    background: transparent;
    border: 0;
    border-radius: .5rem;
    color: var(--primary);
    font-size: .875rem;
    text-align: start;
}
.copy-host code { color: var(--ink); user-select: all; }
.copy-host[aria-disabled=true] { opacity: .6; cursor: progress; }
.text-action { min-height: 2.5rem; padding: 0; background: none; }
.text-action[aria-expanded=true] .icon:last-child { rotate: 180deg; }
.instructions { display: grid; grid-column: 1 / -1; gap: 1rem; padding-top: .875rem; border-top: 1px solid var(--line); }
.instructions strong { display: block; margin-bottom: .25rem; color: var(--ink); font-weight: 630; }
@container (min-width: 42rem) {
    .domain-setup { grid-template-columns: minmax(0, 1fr) auto; column-gap: 1rem; }
    .instructions { grid-template-columns: 1fr 1fr 1.4fr; }
}
@media (hover: hover) {
    .copy-host:hover:not([aria-disabled=true]) { background: var(--soft); }
}
</style>
