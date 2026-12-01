<script setup lang="ts">
import { ArrowUpRight, ChevronDown, MessagesSquare } from '@lucide/vue'
import { help } from '../../content/public-pages.json'
</script>

<template>
    <article class="info-page">
        <header class="page-heading"><div><h1>{{ help.heading }}</h1><p>{{ help.intro }}</p></div></header>
        <div class="faq">
            <details v-for="section in help.sections" :key="section.heading">
                <summary>{{ section.heading }} <ChevronDown aria-hidden="true" /></summary>
                <p>{{ section.text }}</p>
            </details>
        </div>
        <div class="support">
            <h2 class="icon-heading"><MessagesSquare aria-hidden="true" /> Остались вопросы?</h2>
            <a class="btn neutral-btn" href="https://t.me/skorleep" target="_blank" rel="noopener noreferrer">Написать в Telegram <ArrowUpRight aria-hidden="true" /></a>
        </div>
    </article>
</template>
