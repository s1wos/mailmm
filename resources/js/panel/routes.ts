import type { Router, RouteRecordRaw } from 'vue-router'

export const adminSections = {
    dashboard: { path: '/admin', icon: 'layout-dashboard', label: 'Обзор', title: 'Обзор почты' },
    archive: { path: '/admin/archive', icon: 'archive', label: 'Архив писем' },
    mailboxes: { path: '/admin/mailboxes', icon: 'mails', label: 'Ящики' },
    'temporary-mailboxes': { path: '/admin/temporary-mailboxes', icon: 'timer', label: 'Временные ящики' },
    errors: { path: '/admin/errors', icon: 'triangle-alert', label: 'Ошибки' },
    settings: { path: '/admin/settings', icon: 'settings-2', label: 'Настройки' },
} as const

export const panelTabs: string[] = Object.values(adminSections).map(section => section.path)
const pages = [...panelTabs, '/admin/login', '/admin/messages/:id(\\d+)']
export const panelRoutes: RouteRecordRaw[] = pages.map(path => ({
    path, component: () => import('./PanelPage.vue'), meta: { panel: true },
}))

export function panelLoginTarget(router: Router, next: unknown, fallback: string): { page: string, download?: string } {
    for (const target of [next, fallback]) {
        if (typeof target !== 'string' || !/^\/admin(?:[/?#]|$)/.test(target)) continue
        const attachment = /^(\/admin\/messages\/\d+)\/attachments\/\d+(?:\?[^#]*)?$/.exec(target)
        if (attachment) return { page: attachment[1], download: target }
        const resolved = router.resolve(target)
        if (resolved.meta.panel && !/^\/admin\/login\/?$/i.test(resolved.path)) return { page: resolved.fullPath }
    }
    return { page: '/admin' }
}
