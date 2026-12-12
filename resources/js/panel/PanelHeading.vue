<script setup lang="ts">
import PanelIcon from './PanelIcon.vue'
import PanelAddress from './PanelAddress.vue'
import { usePanelDomains } from './domainVisibility'
import type { PanelUser } from './types'

defineProps<{ title: string, user: PanelUser }>()
const domainsVisible = usePanelDomains()
</script>

<template>
    <header class="page-heading">
        <div><h1>{{ title }}</h1><p v-if="!user.is_admin"><PanelAddress :address="user.email" /></p></div>
        <div class="identity" :title="domainsVisible ? user.email : undefined">
            <span class="identity-icon"><PanelIcon name="user-round" /></span>
            <span class="identity-text"><strong>{{ user.is_admin ? 'Администратор' : 'Владелец ящика' }}</strong><PanelAddress :address="user.email" /></span>
        </div>
    </header>
</template>
