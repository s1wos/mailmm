<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { X } from '@lucide/vue'
import MessageFolderAction from '../components/MessageFolderAction.vue'
import PanelHeading from './PanelHeading.vue'
import PanelAddress from './PanelAddress.vue'
import { usePanelDomains } from './domainVisibility'
import PanelIcon from './PanelIcon.vue'
import PanelLetters from './PanelLetters.vue'
import PanelPagination from './PanelPagination.vue'
import PanelPasswordForm from './PanelPasswordForm.vue'
import ForwardingRuleForm from './ForwardingRuleForm.vue'
import { formatCount } from './format'
import type { ArchivePage, ForwardingRule } from './types'
import { usePanelForm } from './usePanelForm'

const props = defineProps<{
    page: ArchivePage
    refresh?: 'loading' | 'failed'
    refreshFolder?: () => Promise<boolean>
    searchValue?: string
    searchRecipient?: string
    searchStatus?: 'editing' | 'loading' | 'failed'
    delivery?: ArchivePage['delivery']
    shortSearch?: boolean
}>()
const emit = defineEmits<{ retry: [], ruleUpdated: [rule: ForwardingRule], searchInput: [text: string], search: [delivery?: ArchivePage['delivery']] }>()
const deliveryOptions = { mailbox: 'В ящики', unassigned: 'Без ящика', all: 'Все' }
const router = useRouter()
const passwordForm = usePanelForm()
defineExpose({ passwordState: passwordForm.state })
const listPath = computed(() => props.page.user.is_admin ? '/admin/archive' : '/admin')
const filterName = computed(() => props.page.user.is_admin ? 'search' : 'q')
const activeFilter = computed(() => props.page.user.is_admin ? props.page.recipient || String(props.page.listQuery.search ?? '') : props.page.q || '')
const filter = ref(activeFilter.value)
watch([activeFilter, () => props.page.folder], () => { filter.value = activeFilter.value })
const searchInput = ref<HTMLInputElement>()
const domainsVisible = usePanelDomains()
const field = computed({
    get: () => props.page.user.is_admin ? props.searchValue ?? activeFilter.value : filter.value,
    set(text: string) {
        if (props.page.user.is_admin) emit('searchInput', text)
        else filter.value = text
    },
})
const trash = computed(() => props.page.folder === 'trash')
const maskRecipient = computed(() => {
    const recipient = props.searchRecipient ?? props.page.recipient
    return !domainsVisible.value && props.page.user.is_admin && props.searchStatus !== 'editing'
        && !!recipient && field.value === recipient
})
const listTitle = computed(() => {
    if (trash.value) return 'Корзина'
    if (props.page.user.is_admin && activeFilter.value) return props.searchStatus ? 'Предыдущие результаты' : 'Результаты поиска'
    if (props.page.user.is_admin) return 'Письма'
    return 'Входящие'
})
const emptyState = computed(() => {
    if (trash.value) return { label: 'Корзина пуста', hint: '' }
    if (!activeFilter.value) return { label: 'Писем пока нет', hint: 'Здесь появится входящая почта.' }
    return props.page.user.is_admin && props.page.recipient
        ? { label: 'Для этого адреса писем пока нет', hint: 'Проверьте адрес получателя или сбросьте поиск.' }
        : { label: 'Писем по этому запросу нет', hint: 'Измените запрос или сбросьте поиск.' }
})

function search() {
    if (props.page.user.is_admin) return emit('search')
    filter.value = filter.value.trim()
    return router.push({ path: listPath.value, query: filter.value ? { q: filter.value } : {} })
}

function clearSearch() {
    field.value = ''
    searchInput.value?.focus()
}
</script>

<template>
    <PanelHeading
        :title="page.user.is_admin ? 'Архив писем' : 'Моя почта'"
        :user="page.user"
    />
    <details v-if="!page.user.is_admin && !trash" class="owner-password">
        <summary class="button secondary"><PanelIcon name="key-round" />Сменить пароль</summary>
        <PanelPasswordForm class="card form-card" action="/admin/account/password" :form="passwordForm" />
    </details>
    <ForwardingRuleForm v-if="!page.user.is_admin && !trash && page.forwarding" :key="page.user.id" :rule="page.forwarding"
        :server-time="page.serverTime" @updated="$emit('ruleUpdated', $event)" @refresh="$emit('retry')" />
    <form v-if="page.user.is_admin || (page.searchEnabled && !trash)" class="search-form" :class="{ card: !page.user.is_admin }" role="search" method="get" :action="listPath" @submit.prevent="search">
        <div v-if="page.user.is_admin" class="archive-delivery" role="group" aria-label="Доставка писем">
            <button v-for="(label, key) in deliveryOptions" :key="key" type="button" class="button"
                :aria-pressed="(delivery ?? page.delivery) === key" :disabled="shortSearch" @click="emit('search', key)">
                {{ label }}
            </button>
        </div>
        <div class="search-caption">
            <label :for="filterName">{{ page.user.is_admin ? 'Поиск по теме или получателю' : 'Тема или отправитель' }}</label>
            <p v-if="page.user.is_admin" id="archive-search-hint" class="hint" role="status">
                <template v-if="searchStatus === 'loading'">Ищем письма…</template>
                <template v-else-if="searchStatus === 'failed'">
                    Не удалось обновить список писем.
                    <button type="button" class="text-action" @click="$emit('search')">Повторить</button>
                </template>
                <template v-else>От 2 символов</template>
            </p>
        </div>
        <div class="search-row">
            <span class="input-icon">
                <PanelIcon name="search" />
                <input :id="filterName" ref="searchInput" v-model="field" :name="filterName" :type="page.user.is_admin ? 'text' : 'search'"
                    :class="{ 'masked-recipient': maskRecipient }"
                    :role="page.user.is_admin ? 'searchbox' : undefined" enterkeyhint="search"
                    :aria-describedby="page.user.is_admin ? 'archive-search-hint' : undefined"
                    :placeholder="page.user.is_admin ? 'Слово или начало адреса' : 'Тема, имя или email'" :maxlength="page.user.is_admin ? 254 : 200"
                    @keydown.esc="page.user.is_admin && clearSearch()">
                <PanelAddress v-if="maskRecipient" class="search-recipient" :address="field" aria-hidden="true" />
                <button v-if="page.user.is_admin && field" class="search-clear" type="button" aria-label="Очистить поиск" title="Очистить поиск" @click="clearSearch">
                    <X class="icon" aria-hidden="true" />
                </button>
            </span>
            <button v-if="!page.user.is_admin" class="button primary" type="submit">Найти</button>
            <RouterLink v-if="!page.user.is_admin && activeFilter" class="text-action" :to="listPath">Сбросить</RouterLink>
        </div>
    </form>
    <section v-if="!searchStatus || page.messages.data.length" class="card mail-card">
        <div class="card-heading">
            <h2 class="icon-heading" tabindex="-1">
                {{ listTitle }}
                <span v-if="!searchStatus && !refresh" class="count">{{ formatCount(page.messages.total) }}</span>
            </h2>
        </div>
        <p v-if="refresh === 'loading'" role="status">Обновляем список писем…</p>
        <p v-else-if="refresh === 'failed'" role="status">
            Не удалось обновить список писем.
            <button type="button" class="button secondary" @click="$emit('retry')">Повторить</button>
        </p>
        <PanelLetters
            v-if="!refresh || page.messages.data.length"
            :letters="page.messages.data"
            :is-admin="page.user.is_admin"
            :list-query="page.listQuery"
            :skip-history-back="!!searchStatus"
            :empty-label="emptyState.label"
            :empty-icon="trash ? 'trash' : 'inbox'"
            :empty-hint="emptyState.hint"
        >
            <template v-if="!page.user.is_admin && page.can_manage_trash && page.folder && page.reset_revision !== undefined && refreshFolder" #action="{ letter }">
                <MessageFolderAction compact :id="letter.id" :subject="letter.subject"
                    :folder="page.folder" :revision="page.reset_revision" :refresh="refreshFolder" />
            </template>
        </PanelLetters>
        <PanelPagination v-if="!searchStatus && !refresh" :pages="page.messages" label="Страницы писем" />
    </section>
</template>
