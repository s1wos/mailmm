import { watch } from 'vue'
import { createRouter, createWebHistory } from 'vue-router'
import { pages } from '../i18n/pages'
import { locale, setPanelLocale } from '../locale'
import AppLayout from '../layout/AppLayout.vue'
import Home from '../pages/Home.vue'
import Help from '../pages/Help.vue'
import About from '../pages/About.vue'

import { panelRoutes } from '../panel/routes'
import { resetScrollRestoration, scrollBehavior } from './scroll'

declare module 'vue-router' {
    interface RouteMeta {
        publicPage?: keyof typeof pages.value
    }
}

export const router = createRouter({
    history: createWebHistory(),
    routes: [{
        path: '/',
        component: AppLayout,
        children: [
            { path: pages.value.home.path, component: Home, meta: { publicPage: 'home' } },
            { path: pages.value.help.path, component: Help, meta: { publicPage: 'help' } },
            { path: pages.value.about.path, component: About, meta: { publicPage: 'about' } },
        ],
    }, ...panelRoutes],
    scrollBehavior,
})

router.beforeEach(resetScrollRestoration)
router.afterEach((to, from, failure) => {
    if (failure) return
    const inPanel = Boolean(to.meta.panel)
    setPanelLocale(inPanel)
    document.getElementById('public-css')?.setAttribute('media', inPanel ? 'not all' : 'all')
    const panelCss = document.querySelector<HTMLLinkElement>('#panel-css')
    if (panelCss) {
        panelCss.media = inPanel ? 'all' : 'not all'
        if (inPanel && !panelCss.hasAttribute('href') && panelCss.dataset.href) {
            panelCss.href = panelCss.dataset.href
        }
    }
    document.querySelector('meta[name="robots"]')?.setAttribute('content', inPanel ? 'noindex' : 'index,follow')
    document.querySelector('meta[name="theme-color"]')?.setAttribute('content', inPanel ? '#e9ebfa' : '#e5e6f5')
    if (!to.meta.publicPage && (!inPanel || !from.meta.panel)) document.title = (to.meta.title ?? 'Панель') + ' · mailmm'
})

watch([router.currentRoute, locale], ([route, language]) => {
    document.documentElement.lang = language
    const page = route.meta.publicPage && pages.value[route.meta.publicPage]
    const description = document.head.querySelector<HTMLMetaElement>('meta[name="description"]')
    const canonical = document.head.querySelector<HTMLLinkElement>('link[rel="canonical"]')
    if (page) {
        document.title = page.title
        const meta = description ?? document.head.appendChild(document.createElement('meta'))
        meta.name = 'description'
        meta.content = page.description
        const link = canonical ?? document.head.appendChild(document.createElement('link'))
        link.rel = 'canonical'
        link.href = document.documentElement.dataset.siteUrl + page.path
    } else {
        description?.remove()
        canonical?.remove()
    }
})
