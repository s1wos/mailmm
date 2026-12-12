<script setup lang="ts">
import { computed } from 'vue'
import { usePanelDomains } from './domainVisibility'

const props = defineProps<{ address: string }>()
const domainsVisible = usePanelDomains()
const split = computed(() => props.address.lastIndexOf('@') + 1)
</script>

<template>
    <span>{{ domainsVisible || !split ? address : address.slice(0, split) }}<span v-if="!domainsVisible && split" class="masked-domain" aria-hidden="true">{{ address.slice(split) }}</span></span>
</template>

<style scoped>
.masked-domain { filter: blur(.3em); }
</style>
