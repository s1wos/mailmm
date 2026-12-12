<script setup lang="ts">
import { ArrowUpRight, ChevronDown, MessagesSquare } from '@lucide/vue'
import { navigationText, pages } from '../i18n/pages'
</script>

<template>
    <article class="info-page">
        <header class="page-heading"><div><h1>{{ pages.help.heading }}</h1><p>{{ pages.help.intro }}</p></div></header>
        <div class="faq">
            <details v-for="(section, index) in pages.help.sections" :key="index">
                <summary>{{ section.heading }} <ChevronDown aria-hidden="true" /></summary>
                <p>{{ section.text }}</p>
            </details>
        </div>
        <div class="support">
            <h2 class="icon-heading"><MessagesSquare aria-hidden="true" /> {{ navigationText.support }}</h2>
            <a class="btn neutral-btn" href="https://t.me/skorleep" target="_blank" rel="noopener noreferrer">{{ navigationText.contact }} <ArrowUpRight aria-hidden="true" /></a>
        </div>
    </article>
</template>
