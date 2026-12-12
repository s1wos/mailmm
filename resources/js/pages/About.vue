<script setup lang="ts">
import { Archive, ArrowRight, Clock3, KeyRound } from '@lucide/vue'
import { navigationText, pages } from '../i18n/pages'

const icons = [Clock3, KeyRound, Archive]
</script>

<template>
    <article class="info-page">
        <header class="page-heading"><div><h1>{{ pages.about.heading }}</h1><p>{{ pages.about.intro }}</p></div></header>
        <div class="about-grid">
            <section v-for="(section, index) in pages.about.sections" :key="index" class="info-card" :class="{ 'info-wide': index === 2 }">
                <h2 class="icon-heading"><component :is="icons[index]" aria-hidden="true" /> {{ section.heading }}</h2>
                <p>{{ section.text }}</p>
                <RouterLink v-if="index === 0" class="text-btn" to="/">{{ navigationText.openMail }} <ArrowRight aria-hidden="true" /></RouterLink>
            </section>
        </div>
    </article>
</template>
