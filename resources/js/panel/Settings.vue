<script setup lang="ts">
import { computed, reactive } from 'vue'
import DomainDelivery from './DomainDelivery.vue'
import DomainSetup from './DomainSetup.vue'
import PanelHeading from './PanelHeading.vue'
import PanelAddress from './PanelAddress.vue'
import PanelIcon from './PanelIcon.vue'
import PanelPasswordForm from './PanelPasswordForm.vue'
import type { SettingsPage } from './types'
import { usePanelForm } from './usePanelForm'

const props = defineProps<{ page: SettingsPage }>()
const emit = defineEmits<{ domainsUpdated: [domains: SettingsPage['domains']] }>()
const panelForm = usePanelForm(() => props.page.user.is_admin)
const { state, submit, messageFor } = panelForm
const domainsPath = '/admin/settings/domains'
const issuancePath = '/admin/settings/issuance'
const notices = reactive<Record<string, string>>({})
const issuingDomains = computed(() => props.page.domains.filter(domain => domain.issuance_enabled).length)

async function save(event: SubmitEvent, method: 'POST' | 'PATCH', previousPolicy?: boolean) {
    const form = event.currentTarget as HTMLFormElement
    const action = form.getAttribute('action')!
    delete notices[action]
    const result = await submit<{ message: string, domains?: SettingsPage['domains'] }>(event, method)
    if (!result) {
        if (previousPolicy !== undefined) form.querySelector<HTMLInputElement>('.switch')!.checked = previousPolicy
        return
    }
    if (result.domains) emit('domainsUpdated', result.domains)
    if (method === 'POST') form.reset()
    notices[action] = result.message
}
</script>

<template>
    <PanelHeading title="Настройки" :user="page.user" />
    <div class="settings-grid">
        <section class="card form-card domain-settings" aria-labelledby="domains-title">
            <div class="card-heading">
                <div class="domain-title">
                    <h2 id="domains-title" class="icon-heading"><PanelIcon name="globe" />Почтовые домены</h2>
                    <span class="count">{{ page.domains.length }}</span>
                </div>
                <RouterLink class="text-action" to="/admin/archive?delivery=all">
                    <PanelIcon name="archive" />Поиск в архиве
                </RouterLink>
            </div>
            <div v-if="page.domains.length" class="domain-columns" aria-hidden="true">
                <span>Домен</span>
                <span>Режим</span>
                <span>Неизвестные адреса</span>
                <span>Выдача временных адресов</span>
            </div>
            <ul v-if="page.domains.length" class="domain-list" role="list" aria-labelledby="domains-title">
                <li v-for="domain in page.domains" :key="domain.id" class="domain-info">
                    <div class="domain-summary">
                        <strong>{{ domain.name }}</strong>
                        <div class="domain-mode">
                            <span :class="{ enabled: domain.issuance_enabled }">{{ domain.issuance_enabled ? 'Приём и выдача' : 'Только приём' }}</span>
                        </div>
                    </div>
                    <DomainDelivery v-if="page.user.is_admin" :domain="domain.name" :domain-id="domain.id" />
                    <form class="domain-policy" method="post" :action="domainsPath + '/' + domain.id" @submit.prevent="save($event, 'PATCH', domain.reject_unknown)">
                        <label class="toggle-field">
                            <span class="policy-label">Неизвестные адреса</span>
                            <input type="hidden" name="reject_unknown" value="0">
                            <input type="checkbox" class="switch" name="reject_unknown" value="1" :checked="domain.reject_unknown"
                                :data-test="'reject-unknown-' + domain.name" :disabled="state.pending"
                                :aria-label="'Отклонять письма на несуществующие адреса на ' + domain.name"
                                @change="($event.currentTarget as HTMLInputElement).form!.requestSubmit()">
                            <span class="reject">Отклонять</span>
                            <span class="archive">В архив</span>
                        </label>
                    </form>
                    <form class="domain-issuance" method="post" :action="domainsPath + '/' + domain.id" @submit.prevent="save($event, 'PATCH')">
                        <input type="hidden" name="issuance_enabled" :value="domain.issuance_enabled ? '0' : '1'">
                        <button class="button secondary" type="submit" :disabled="state.pending"
                            :aria-label="(domain.issuance_enabled ? 'Остановить выдачу на ' : 'Включить выдачу на ') + domain.name">
                            <PanelIcon :name="domain.issuance_enabled ? 'pause' : 'play'" />
                            {{ domain.issuance_enabled ? 'Остановить выдачу' : 'Включить выдачу' }}
                        </button>
                    </form>
                    <template v-if="state.action === domainsPath + '/' + domain.id">
                        <p v-if="state.pending" class="hint" role="status">Сохраняем…</p>
                        <p v-if="state.fields.issuance_enabled || state.fields.reject_unknown" class="error" role="alert">Не удалось изменить режим домена.</p>
                        <p v-if="state.message" class="error" role="alert">{{ state.message }}</p>
                    </template>
                    <p v-if="notices[domainsPath + '/' + domain.id]" class="saved" role="status">
                        <PanelIcon name="check" />{{ notices[domainsPath + '/' + domain.id] }}
                    </p>
                </li>
            </ul>
            <p v-else class="description">Пока нет доменов. Добавьте первый домен, чтобы принимать почту.</p>
            <form class="new-domain" method="post" :action="domainsPath" @input="delete notices[domainsPath]" @submit.prevent="save($event, 'POST')">
                <label for="domain-name">Новый домен</label>
                <div class="domain-entry">
                    <div>
                        <span class="input-icon">
                            <PanelIcon name="globe" />
                            <input id="domain-name" name="name" spellcheck="false" autocapitalize="none" placeholder="inbox.example.com" required
                                :readonly="state.pending && state.action === domainsPath"
                                :aria-invalid="state.fields.name ? true : undefined" :aria-describedby="state.fields.name ? 'name-error' : undefined">
                        </span>
                        <p v-if="state.fields.name" id="name-error" class="error" role="alert">{{ state.fields.name[0] }}</p>
                    </div>
                    <button class="button primary" type="submit" :disabled="state.pending">
                        <PanelIcon name="plus" />{{ state.pending && state.action === domainsPath ? 'Добавляем…' : 'Добавить домен' }}
                    </button>
                </div>
                <p v-if="messageFor(domainsPath)" class="error" role="alert">{{ state.message }}</p>
                <p v-if="notices[domainsPath]" class="saved" role="status"><PanelIcon name="check" />{{ notices[domainsPath] }}</p>
            </form>
            <DomainSetup :mx-host="page.mxHost" />
        </section>
        <section class="card form-card guest-settings" aria-labelledby="guest-title">
            <h2 id="guest-title" class="icon-heading"><PanelIcon name="inbox" />Временные ящики</h2>
            <form class="stack-form" method="post" :action="issuancePath" @submit.prevent="save($event, 'PATCH')">
                <label class="toggle-field" for="guest-issuance">
                    <span>Выдавать гостевые адреса</span>
                    <input type="hidden" name="guest_issuance_enabled" value="0">
                    <input class="switch" type="checkbox" name="guest_issuance_enabled" id="guest-issuance" value="1"
                        :checked="page.guestIssuanceEnabled" :disabled="state.pending" @change="delete notices[issuancePath]"
                        :aria-describedby="state.fields.guest_issuance_enabled ? 'guest-hint guest-issuance-error' : 'guest-hint'">
                </label>
                <p id="guest-hint" class="description">Пауза остановит выдачу новых адресов на всех доменах. Действующие ящики продолжат получать почту до конца срока.</p>
                <p v-if="issuingDomains" class="domain-total">Домены с выдачей <strong>{{ issuingDomains }} из {{ page.domains.length }}</strong></p>
                <p v-else class="description">Чтобы гости могли получать адреса, включите выдачу хотя бы на одном домене.</p>
                <p v-if="state.fields.guest_issuance_enabled" id="guest-issuance-error" class="error" role="alert">Не удалось изменить режим выдачи.</p>
                <p v-if="messageFor(issuancePath)" class="error" role="alert">{{ state.message }}</p>
                <button class="button primary" type="submit" :disabled="state.pending">
                    <PanelIcon name="check" />{{ state.pending && state.action === issuancePath ? 'Сохраняем…' : 'Сохранить' }}
                </button>
                <p v-if="notices[issuancePath]" class="saved" role="status"><PanelIcon name="check" />{{ notices[issuancePath] }}</p>
            </form>
        </section>
        <section class="card form-card password-settings" aria-labelledby="password-title">
            <div class="password-heading">
                <h2 id="password-title" class="icon-heading"><PanelIcon name="shield-check" />Пароль администратора</h2>
                <PanelAddress :address="page.user.email" />
            </div>
            <PanelPasswordForm admin action="/admin/settings/password" :form="panelForm" />
        </section>
    </div>
</template>

<style scoped>
.settings-grid {
    display: grid;
    grid-template-columns: minmax(0, 2fr) minmax(0, 3fr);
    gap: 1.25rem;
    overflow-wrap: anywhere;
}
.settings-grid .card {
    container-type: inline-size;
    border: 1px solid transparent;
    box-shadow: 0 0 0 1px oklch(0 0 0 / .06), 0 1px 2px -1px oklch(0 0 0 / .06), 0 2px 4px oklch(0 0 0 / .04);
}
.settings-grid :deep(.icon-heading .icon) { padding: .625rem; stroke-width: 2.5px; }
.settings-grid :deep(.text-action .icon) { width: 1rem; height: 1rem; stroke-width: 2px; }
.settings-grid :deep(.button) { -webkit-tap-highlight-color: transparent; }
.settings-grid :deep(.button:has(.icon:first-child)) { padding-inline-start: calc(.95rem - 2px); }
.new-domain label, .settings-grid :deep(.admin-password label) { margin-bottom: .4375rem; font-size: .875rem; font-weight: 600; }
.settings-grid :deep(.input-icon > input), .domain-entry .button {
    min-height: max(48px, 3rem);
    border-radius: .75rem;
}
.settings-grid :deep(.input-icon > input) {
    padding-block: .625rem;
    border: 0;
    background: color-mix(in srgb, var(--line) 55%, var(--paper));
    caret-color: var(--mm-focus);
    font-size: .9375rem;
    line-height: 1.4;
}
.settings-grid :deep(.input-icon > input::placeholder) { color: var(--muted); opacity: 1; }
.settings-grid :deep(.input-icon > input:focus) {
    background: var(--soft);
    box-shadow: inset 0 -2px var(--primary);
}
.settings-grid :deep(.input-icon > input[aria-invalid=true]:not(:focus)) {
    background: color-mix(in srgb, #a52f34 6%, var(--paper));
    box-shadow: inset 0 -2px #a52f34;
}
.settings-grid :deep(.input-icon:has([aria-invalid=true]):not(:focus-within) .icon) { color: #a52f34; }
.settings-grid :deep(.input-icon > input:read-only) { cursor: progress; color: var(--muted); }
.saved { display: flex; align-items: center; gap: .375rem; font-size: .8125rem; color: #265f43; }
.saved .icon { width: 1rem; height: 1rem; stroke-width: 2px; }

.domain-settings { --action-width: 11.75rem; grid-column: 1 / -1; }
.domain-title { display: flex; align-items: center; gap: .625rem; }
.domain-columns, .domain-info {
    display: grid;
    grid-template-columns: minmax(0, 1.4fr) minmax(8.5rem, 1fr) minmax(9rem, 1fr) var(--action-width);
    column-gap: 1rem;
    align-items: start;
}
.domain-columns { padding-block: .5rem; color: var(--muted); font-size: .75rem; font-weight: 580; }
.domain-columns span:last-child { text-align: center; }
.domain-list { margin: 0; padding: 0; list-style: none; border-bottom: 1px solid var(--line); }
.domain-info { padding-block: .875rem; border-top: 1px solid var(--line); }
.domain-info > p { grid-column: 1 / -1; margin: .5rem 0 0; }
.domain-summary { display: contents; }
.domain-summary strong { grid-area: 1 / 1; font-size: .9375rem; font-weight: 670; }
/* Keep the disclosure under the name and give the opened check the full row. */
.domain-info details { grid-area: 2 / 1 / 3 / -1; }
.domain-mode { grid-area: 1 / 2 / 3; }
.domain-policy { grid-area: 1 / 3 / 3; }
.domain-issuance { grid-area: 1 / 4 / 3; }
.domain-mode, .domain-policy, .domain-issuance { display: flex; align-items: center; min-height: 3.25rem; }
.domain-mode span {
    display: inline-flex;
    align-items: center;
    gap: .375rem;
    padding: .25rem .625rem;
    border-radius: 2rem;
    background: var(--soft);
    color: var(--mm-focus);
    font-size: .75rem;
    font-weight: 590;
}
.domain-mode span::before { content: ''; flex: none; width: .375rem; height: .375rem; background: currentColor; border-radius: 50%; }
.domain-mode .enabled { color: #256044; background: #e9f7ef; }
.domain-policy .toggle-field { gap: .5rem; padding: 0; min-height: 2.75rem; background: none; border: 0; font-weight: 540; }
.policy-label, .switch:checked ~ .archive, .switch:not(:checked) ~ .reject { display: none; }
.domain-issuance .button, .domain-entry .button { width: 100%; }
.new-domain { margin-top: 1.125rem; }
.new-domain .saved { margin-top: .5rem; }
.domain-entry { display: grid; grid-template-columns: minmax(0, 1fr) var(--action-width); gap: .75rem; align-items: start; }

.password-heading, .domain-total { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: .5rem; font-size: .8125rem; color: var(--muted); }
.password-heading h2, .domain-total strong { color: var(--ink); }
.guest-settings, .guest-settings form { display: flex; flex-direction: column; }
.guest-settings form { flex: 1; }
.guest-settings .button { margin-top: auto; }
.guest-settings .description { margin: 0; }
.domain-total { padding-bottom: .75rem; border-bottom: 1px solid var(--line); }
.domain-total strong { font-variant-numeric: tabular-nums; }

@container (width < 43rem) {
    .domain-columns { display: none; }
    .domain-info { grid-template-columns: minmax(0, 1fr) var(--action-width); }
    .domain-summary { grid-column: 1 / -1; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: .5rem; }
    .domain-mode { min-height: 0; }
    .domain-policy, .domain-issuance { grid-area: auto; min-height: 0; margin-top: .5rem; }
    .policy-label { display: block; }
}
@container (width < 33rem) {
    .domain-info, .domain-entry { grid-template-columns: minmax(0, 1fr); }
    .domain-policy .toggle-field { width: 100%; }
    .policy-label { margin-inline-end: auto; }
    .domain-policy :is(.archive, .reject) { flex: none; width: 4.375rem; }
}
@media (max-width: 1100px) {
    .settings-grid { grid-template-columns: minmax(0, 1fr); gap: 1rem; }
}
@media (max-width: 640px) {
    .settings-grid { gap: .875rem; }
    .settings-grid :deep(.input-icon > input) { font-size: 1rem; }
    .settings-grid :deep(.button) { min-height: 2.75rem; }
    .guest-settings .button, .settings-grid :deep(.admin-password .button) { width: 100%; }
}
@media (hover: hover) {
    .settings-grid :deep(.input-icon > input:read-write:hover:not(:focus, [aria-invalid=true])) { background: var(--line); }
    .toggle-field:has(:enabled):hover { color: var(--mm-focus); }
}
@media (forced-colors: active) {
    .settings-grid :deep(.input-icon > input) { border: 1px solid FieldText; }
}
</style>
