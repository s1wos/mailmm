<script setup lang="ts">
import { nextTick, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { ArrowLeft, CircleHelp, Globe, Inbox, Info, Menu, X } from '@lucide/vue'
import { locale, setLocale } from '../locale'
import { navigationText as text } from '../i18n/pages'
import { useEmailStore } from '../stores/emailStore'
import { useActionGuard, useNavigationGuard } from '../useActionGuard'
import { finishScrollRestoration } from '../router/scroll'

const route = useRoute()
const store = useEmailStore()
const navigation = useNavigationGuard(() => store.isAdmin)
const actions = useActionGuard(() => store.isAdmin)
const menuOpen = ref(false)
const menuButton = ref<HTMLButtonElement | null>(null)
const main = ref<HTMLElement | null>(null)
const renderedPath = ref('')

onMounted(() => { renderedPath.value = route.path })
watch([() => route.fullPath, renderedPath, () => store.loading || store.rotating], ([fullPath, rendered, loading]) => {
    if (rendered === route.path && (rendered !== '/' || !loading)) {
        finishScrollRestoration(fullPath, store.mailbox?.id, store.messages)
    }
}, { flush: 'post' })

watch(() => route.path, async () => {
    menuOpen.value = false
    await nextTick()
    main.value?.focus({ preventScroll: true })
})

function closeMenu() {
    if (!menuOpen.value) return
    menuOpen.value = false
    menuButton.value?.focus()
}

function toggleMenu() {
    const open = !menuOpen.value
    actions.run('menu:' + open, 300, () => { menuOpen.value = open })
}

function switchLanguage() {
    menuOpen.value = false
    setLocale(locale.value === 'ru' ? 'en' : 'ru')
}

function closeMenuOnFocusOut(event: FocusEvent) {
    if (event.relatedTarget instanceof Node && !(event.currentTarget as HTMLElement).contains(event.relatedTarget)) {
        menuOpen.value = false
    }
}
</script>

<template>
    <a class="skip" href="#main">{{ text.skip }}</a>
    <div class="workspace-shell" :class="{ 'mail-workspace': route.path === '/' }" @click.capture="navigation.capture">
        <header class="site-header" @keydown.esc="closeMenu" @focusout="closeMenuOnFocusOut">
            <RouterLink to="/" class="brand" :aria-label="text.home" @click="closeMenu">mailmm</RouterLink>
            <button ref="menuButton" class="menu-toggle icon-button" type="button" aria-controls="site-nav"
                :aria-expanded="menuOpen" :aria-label="menuOpen ? text.closeMenu : text.openMenu" @click="toggleMenu">
                <component :is="menuOpen ? X : Menu" aria-hidden="true" />
            </button>
            <nav id="site-nav" class="site-nav" :class="{ 'menu-open': menuOpen }" :aria-label="text.navigation">
                <RouterLink to="/" @click="closeMenu"><Inbox aria-hidden="true" /> {{ text.mail }}</RouterLink>
                <RouterLink to="/about" @click="closeMenu"><Info aria-hidden="true" /> {{ text.about }}</RouterLink>
                <RouterLink to="/help" @click="closeMenu"><CircleHelp aria-hidden="true" /> {{ text.help }}</RouterLink>
                <RouterLink v-if="route.path === '/' && store.panelUrl" :to="store.panelUrl">
                    <ArrowLeft aria-hidden="true" /> {{ text.panel }}
                </RouterLink>
            </nav>
            <button type="button" class="language-switch" :lang="locale === 'ru' ? 'en' : 'ru'"
                :aria-label="locale === 'ru' ? 'Switch to English' : 'Переключить на русский'" @click="switchLanguage">
                <Globe :size="16" aria-hidden="true" /> {{ locale === 'ru' ? 'EN' : 'RU' }}
            </button>
        </header>
        <main id="main" ref="main" class="workspace-main" tabindex="-1">
            <RouterView v-slot="{ Component, route: viewRoute }">
                <Transition name="page" mode="out-in" @before-leave="renderedPath = ''" @after-enter="renderedPath = viewRoute.path">
                    <component :is="Component" :key="viewRoute.path" />
                </Transition>
            </RouterView>
        </main>
    </div>
</template>

<style scoped>
.brand { margin-inline-end: auto; }
.language-switch {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    min-height: 40px;
    padding: 0 10px;
    border: 1px solid var(--mm-line);
    border-radius: 10px;
    background: var(--mm-surface);
    color: var(--mm-muted);
    font-size: 13px;
    font-weight: 600;
}
.language-switch:is(:hover, :focus-visible) { color: var(--mm-focus); background: var(--mm-primary-soft); }
@media (max-width: 600px) {
    .site-header { gap: 8px; }
}
</style>
