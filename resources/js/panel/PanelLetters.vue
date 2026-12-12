<script setup lang="ts">
import { RouterLink } from 'vue-router'
import PanelIcon from './PanelIcon.vue'
import PanelAddress from './PanelAddress.vue'
import { usePanelDomains } from './domainVisibility'
import { formatSender, formatTimestamp } from './format'
import type { PanelLetterSummary } from './types'

defineProps<{
    letters: PanelLetterSummary[]
    isAdmin: boolean
    listQuery: Record<string, string | number>
    skipHistoryBack?: boolean
    emptyLabel?: string
    emptyIcon?: 'inbox' | 'trash'
    emptyHint: string
}>()
defineSlots<{ action?(props: { letter: PanelLetterSummary }): unknown }>()
const domainsVisible = usePanelDomains()
</script>

<template>
    <div v-if="!letters.length" class="empty-state">
        <strong class="icon-heading"><PanelIcon :name="emptyIcon ?? 'inbox'" /> {{ emptyLabel ?? 'Писем пока нет' }}</strong>
        <p v-if="emptyHint">{{ emptyHint }}</p>
    </div>
    <div v-else class="letter-table" :class="{ 'with-folder-actions': $slots.action }">
        <div class="table-head mail-grid" :class="{ 'owner-grid': !isAdmin }" aria-hidden="true">
            <span>Письмо</span><span v-if="isAdmin">Получатель</span><span>Получено · UTC</span>
        </div>
        <ul class="table-list">
            <li v-for="letter in letters" :key="letter.id">
                <RouterLink
                    class="mail-row mail-grid"
                    :class="{ 'owner-grid': !isAdmin }"
                    :to="{ path: `/admin/messages/${letter.id}`, query: listQuery, state: { panelLetterList: skipHistoryBack ? null : $route.fullPath } }"
                >
                    <span class="cell-lines">
                        <strong>{{ letter.subject || 'Без темы' }}</strong>
                        <small>{{ formatSender(letter) || 'Отправитель не указан' }}</small>
                    </span>
                    <PanelAddress v-if="isAdmin" class="recipient-cell" :address="letter.recipient"
                        :title="domainsVisible ? letter.recipient : undefined" />
                    <time :datetime="letter.received_at">{{ formatTimestamp(letter.received_at) }}</time>
                </RouterLink>
                <slot name="action" :letter="letter" />
            </li>
        </ul>
    </div>
</template>
