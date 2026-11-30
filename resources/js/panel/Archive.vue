<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import PanelHeading from './PanelHeading.vue'
import PanelIcon from './PanelIcon.vue'
import PanelLetters from './PanelLetters.vue'
import PanelPagination from './PanelPagination.vue'
import PanelPasswordForm from './PanelPasswordForm.vue'
import ForwardingRuleForm from './ForwardingRuleForm.vue'
import { formatCount } from './format'
import type { ArchivePage, ForwardingRule } from './types'
import { usePanelForm } from './usePanelForm'

const props = defineProps<{ page: ArchivePage, refresh?: 'loading' | 'failed' }>()
defineEmits<{ retry: [], ruleUpdated: [rule: ForwardingRule] }>()
const router = useRouter()
const passwordForm = usePanelForm()
const listPath = computed(() => props.page.user.is_admin ? '/admin/archive' : '/admin')
const filterName = computed(() => props.page.user.is_admin ? 'recipient' : 'q')
const activeFilter = computed(() => props.page[filterName.value] || '')
const filter = ref(activeFilter.value)
watch([activeFilter, () => props.page.folder], () => { filter.value = activeFilter.value })
const trash = computed(() => props.page.folder === 'trash')
const emptyState = computed(() => {
    if (trash.value) return { label: 'Корзина пуста', hint: '' }
    if (!activeFilter.value) return { label: 'Писем пока нет', hint: 'Здесь появится входящая почта.' }
    return props.page.user.is_admin
        ? { label: 'Для этого адреса писем пока нет', hint: 'Проверьте адрес получателя или сбросьте поиск.' }
        : { label: 'Писем по этому запросу нет', hint: 'Измените запрос или сбросьте поиск.' }
})

function search() {
    filter.value = filter.value.trim()
    return router.push({ path: listPath.value, query: filter.value ? { [filterName.value]: filter.value } : {} })
}
</script>

<template>
    <PanelHeading
        :title="page.user.is_admin ? 'Архив писем' : 'Моя почта'"
        :user="page.user"
        :description="page.user.is_admin ? undefined : page.user.email"
    />
    <details v-if="!page.user.is_admin" class="owner-password">
        <summary class="button secondary"><PanelIcon name="key-round" />Сменить пароль</summary>
        <PanelPasswordForm class="card form-card" action="/admin/account/password" :form="passwordForm" />
    </details>
    <ForwardingRuleForm v-if="!page.user.is_admin && page.forwarding" :key="page.user.id" :rule="page.forwarding"
        :server-time="page.serverTime" @updated="$emit('ruleUpdated', $event)" @refresh="$emit('retry')" />
    <form v-if="page.user.is_admin || (page.searchEnabled && !trash)" class="card search-form" method="get" :action="listPath" @submit.prevent="search">
        <label :for="filterName">{{ page.user.is_admin ? 'Поиск по получателю' : 'Тема или отправитель' }}</label>
        <div class="search-row">
            <span class="input-icon">
                <PanelIcon name="search" />
                <input :id="filterName" v-model="filter" type="search" :name="filterName"
                    :placeholder="page.user.is_admin ? 'Адрес целиком' : 'Тема, имя или email'" :maxlength="page.user.is_admin ? 254 : 200">
            </span>
            <button class="button primary" type="submit">Найти</button>
            <RouterLink v-if="activeFilter" class="text-action" :to="listPath">Сбросить</RouterLink>
        </div>
    </form>
    <section class="card mail-card">
        <div class="card-heading">
            <h2>{{ trash ? 'Корзина' : 'Входящие' }}</h2>
            <span v-if="!refresh" class="count">{{ formatCount(page.messages.total) }}</span>
            <RouterLink v-if="page.can_manage_trash" class="text-action" :to="trash ? '/admin' : '/admin?folder=trash'">
                {{ trash ? 'Во входящие' : 'Корзина' }}
            </RouterLink>
        </div>
        <p v-if="refresh === 'loading'" role="status">Обновляем список писем…</p>
        <p v-if="refresh === 'failed'" role="status">
            Не удалось обновить список писем.
            <button type="button" class="button secondary" @click="$emit('retry')">Повторить</button>
        </p>
        <PanelLetters
            v-if="!refresh || page.messages.data.length"
            :letters="page.messages.data"
            :is-admin="page.user.is_admin"
            :list-query="page.listQuery"
            :empty-label="emptyState.label"
            :empty-hint="emptyState.hint"
        />
        <PanelPagination v-if="!refresh" :pages="page.messages" label="Страницы писем" />
    </section>
</template>
