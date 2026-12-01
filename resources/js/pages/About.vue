<script setup lang="ts">
import { Archive, ArrowRight, Clock3, KeyRound } from '@lucide/vue'
import { about } from '../../content/public-pages.json'

const icons = [Clock3, KeyRound, Archive]
</script>

<template>
    <article class="info-page">
        <header class="page-heading"><div><h1>{{ about.heading }}</h1><p>{{ about.intro }}</p></div></header>
        <div class="about-grid">
            <section v-for="(section, index) in about.sections" :key="section.heading" class="info-card" :class="{ 'info-wide': index === 2 }">
                <h2 class="icon-heading"><component :is="icons[index]" aria-hidden="true" /> {{ section.heading }}</h2>
                <p>{{ section.text }}</p>
                <RouterLink v-if="index === 0" class="text-btn" to="/">Открыть почту <ArrowRight aria-hidden="true" /></RouterLink>
            </section>
        </div>
    </article>
</template>
