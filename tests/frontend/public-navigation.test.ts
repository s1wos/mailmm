import assert from 'node:assert/strict'
import { test } from 'node:test'
import { createPinia } from 'pinia'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createMemoryHistory, createRouter } from 'vue-router'
import {
    finishScrollRestoration, readInboxAnchor, readerMatchesList, resetScrollRestoration, resolveInboxRow, scrollBehavior,
} from '../../resources/js/router/scroll.ts'
import { useEmailStore } from '../../resources/js/stores/emailStore.ts'
import { loadComponent, loadModule } from './vueFixture.ts'

test('a language preference applies to public navigation and help, survives the panel and needs no cookies to render', async t => {
    const layout = await loadComponent('/resources/js/layout/AppLayout.vue')
    const help = await loadComponent('/resources/js/pages/Help.vue')
    const router = createRouter({ history: createMemoryHistory(), routes: [
        { path: '/help', component: help }, { path: '/', component: {} }, { path: '/about', component: {} },
    ] })
    await router.push('/help')
    const render = () => renderToString(createSSRApp(layout).use(createPinia()).use(router))
    assert.match(await render(), /lang="en"/)
    const { locale, setLocale, setPanelLocale } = await loadModule('/resources/js/locale.ts')
    t.after(() => { setPanelLocale(false); setLocale('ru') })
    setLocale('en')
    const html = await render()
    assert.match(html, /How do I receive an email\?/)
    assert.match(html, /About/)
    assert.doesNotMatch(html, /Помощь|О сервисе|Как получить письмо/u)
    setPanelLocale(true)
    assert.equal(locale.value, 'ru')
    setPanelLocale(false)
    assert.equal(locale.value, 'en')
    setLocale('ru')
    assert.match(await render(), /Как получить письмо\?/u)
})

const anchor = {
    mailboxId: 12, messageId: 35, rowTop: -6.5,
    documentTop: 1200, listTop: 0, neighbors: [36, 34, 37, 33],
}

test('switching the public inbox language keeps the open message and its original content', async t => {
    t.mock.getter(globalThis, 'navigator', () => ({ onLine: true }) as Navigator)
    const home = await loadComponent('/resources/js/pages/Home.vue')
    const { setLocale } = await loadModule('/resources/js/locale.ts')
    t.after(() => setLocale('ru'))
    const pinia = createPinia()
    const store = useEmailStore(pinia)
    const letter = { id: 42, from: 'Sender', subject: 'Чек', received_at: '2026-11-23T00:00:00Z', expires_at: '2099-01-02T00:00:00Z' }
    store.mailbox = { id: 1, email: 'box@example.test', expires_at: '2099-01-02T00:00:00Z' }
    store.messages = [{ ...letter, has_attachments: false }]
    store.selectedId = letter.id
    store.detail = { ...letter, body_text: 'Ваш заказ', attachments: [] }
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: home }] })
    await router.push('/')
    const render = () => renderToString(createSSRApp(home).use(pinia).use(router))
    assert.match(await render(), /Входящие/)
    setLocale('en')
    const html = await render()
    for (const text of ['Inbox', 'Check mail', 'Connecting', 'Чек', 'Ваш заказ']) assert.ok(html.includes(text), text)
    assert.doesNotMatch(html, /Входящие|Подключаемся|Проверить почту/)
    assert.equal(store.selectedId, letter.id)
})

test('a reader restores a complete inbox anchor from its own adjacent list entry', () => {
    const list = { current: '/', position: 4, forward: '/#reader', inboxAnchor: anchor }
    const reader = { current: '/#reader', back: '/', position: 5, listPosition: 4, mailboxId: 12, messageId: 35 }
    assert.deepEqual(readInboxAnchor(list), anchor)
    assert.equal(readerMatchesList(reader), true)
    assert.equal(readerMatchesList({ ...reader, back: '/?lang=ru', position: 1, listPosition: 0 }), true)
    assert.equal(readerMatchesList({ ...reader, current: '/help' }), false)
    assert.equal(readerMatchesList({ ...reader, back: '/help' }), false)
    assert.equal(readerMatchesList({ ...reader, listPosition: 2 }), false)
    assert.equal(readerMatchesList({ ...reader, position: 0, listPosition: -1 }), false)
    assert.equal(readerMatchesList({ ...reader, position: '5' }), false)
    assert.equal(readerMatchesList({ ...reader, mailboxId: 0 }), false)
    assert.equal(readerMatchesList({ ...reader, messageId: '35' }), false)
    assert.equal(readerMatchesList({ current: '/#reader', back: null, position: 0 }), false)
    assert.equal(readerMatchesList(null), false)
})

test('missing or malformed reader history carries no usable inbox position', () => {
    assert.equal(readInboxAnchor(null), null)
    assert.equal(readInboxAnchor({ current: '/' }), null)
    for (const inboxAnchor of [
        { messageId: 35 },
        { ...anchor, mailboxId: '12' },
        { ...anchor, rowTop: NaN },
        { ...anchor, neighbors: [36, '34'] },
    ]) {
        assert.equal(readInboxAnchor({ current: '/', inboxAnchor }), null)
    }
})

test('return picks the same message after arrivals or the closest surviving original neighbor', () => {
    assert.equal(resolveInboxRow(anchor, 12, [101, 100, 37, 36, 35, 34, 33]), 35)
    assert.equal(resolveInboxRow(anchor, 12, [101, 37, 34, 33]), 34)
    assert.equal(resolveInboxRow(anchor, 12, [101, 37, 33]), 37)
    assert.equal(resolveInboxRow(anchor, 12, [101]), null)
    assert.equal(resolveInboxRow(anchor, 12, []), null)
    assert.equal(resolveInboxRow(anchor, 13, [35, 34, 33]), null)
    assert.equal(resolveInboxRow(anchor, undefined, [35]), null)
})

test('paired Back restores the row once even when savedPosition arrives after the inbox renders', async t => {
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: {} }] })
    const saved = { left: 0, top: 850 }
    const history = { state: { current: '/', position: 4, forward: '/#reader', inboxAnchor: anchor } }
    let scrollY = 0
    // Two new rows have pushed the opened message down by 124 pixels.
    const row = {
        closest: () => null,
        getBoundingClientRect: () => ({ top: anchor.documentTop + anchor.rowTop + 124 - scrollY }),
        focus: t.mock.fn(),
    }
    Object.assign(globalThis, {
        history,
        window: {
            history, scrollTo: ({ top }: { top: number }) => { scrollY = top },
            scrollBy: ({ top }: { top: number }) => { scrollY += top },
        },
        document: { getElementById: (id: string) => id === 'letter-35' ? row : null },
    })
    t.after(() => {
        resetScrollRestoration()
        for (const key of ['document', 'history', 'window']) Reflect.deleteProperty(globalThis, key)
    })
    const finishInbox = () => finishScrollRestoration('/', anchor.mailboxId, [{ id: 101 }, { id: 100 }, { id: 35 }])
    for (const renderedFirst of [false, true]) {
        resetScrollRestoration()
        scrollY = 0
        row.focus.mock.resetCalls()
        if (renderedFirst) finishInbox()
        assert.equal(await scrollBehavior(router.resolve('/'), router.resolve('/#reader'), saved), false)
        if (!renderedFirst) {
            assert.equal(row.focus.mock.callCount(), 0)
            finishInbox()
        }
        finishInbox()
        assert.equal(row.getBoundingClientRect().top, anchor.rowTop)
        assert.deepEqual(row.focus.mock.calls.map(call => call.arguments), [[{ preventScroll: true }]])
    }
})

test('Back from Help still restores document scroll even when the inbox has an old reader anchor', async t => {
    const router = createRouter({ history: createMemoryHistory(), routes: [
        { path: '/', component: {} }, { path: '/help', component: {} },
    ] })
    const saved = { left: 0, top: 850 }
    const calls: unknown[] = []
    const history = { state: { current: '/', position: 4, forward: '/help', inboxAnchor: anchor } }
    Object.assign(globalThis, { history, window: { history, scrollTo: (options: unknown) => calls.push(options) } })
    resetScrollRestoration()
    t.after(() => {
        resetScrollRestoration()
        Reflect.deleteProperty(globalThis, 'history')
        Reflect.deleteProperty(globalThis, 'window')
    })

    assert.equal(await scrollBehavior(router.resolve('/'), router.resolve('/help'), saved), false)
    finishScrollRestoration('/help')
    assert.deepEqual(calls, [])
    finishScrollRestoration('/', anchor.mailboxId, [{ id: anchor.messageId }])
    assert.deepEqual(calls, [saved])
    finishScrollRestoration('/', anchor.mailboxId, [{ id: anchor.messageId }])
    assert.deepEqual(calls, [saved])
})

test('the public reader opens the panel form only for a forwardable owner letter', async () => {
    const Reader = await loadComponent('/resources/js/components/MessageReader.vue')
    const summary = { id: 37, received_at: '2026-11-23T00:00:00Z', subject: 'Чек' }
    const router = createRouter({ history: createMemoryHistory(), routes: [
        { path: '/', component: Reader }, { path: '/admin/messages/:id', component: {} },
    ] })
    await router.push('/')
    for (const [forwarding, canSend] of [
        [{ available: true, reason: null, content: 'original' }, true],
        [{ available: true, reason: null, content: 'archive' }, true],
        [{ available: false, reason: 'mode_disabled', content: 'archive' }, false], [undefined, false],
    ] as const) {
        const app = createSSRApp(Reader, { summary, message: { ...summary, attachments: [], forwarding }, error: '' })
        const html = await renderToString(app.use(createPinia()).use(router))
        assert.equal(html.includes('href="/admin/messages/37#forward"'), canSend)
        assert.equal(html.includes('Ручная пересылка выключена'), forwarding?.reason === 'mode_disabled')
    }
})

test('only signed-in mailbox navigation links back to the panel', async () => {
    const [layout, card, about, help] = await Promise.all([
        '/resources/js/layout/AppLayout.vue', '/resources/js/components/AddressCard.vue',
        '/resources/js/pages/About.vue', '/resources/js/pages/Help.vue',
    ].map(loadComponent))
    const router = createRouter({
        history: createMemoryHistory(),
        routes: [
            { path: '/', component: card, props: { now: Date.now() } },
            { path: '/about', component: about },
            { path: '/help', component: help },
            { path: '/admin', component: {} },
        ],
    })
    const cases = [
        { path: '/', expected: 'Ваш временный адрес', expires: '2099-01-01', panelUrl: null, showLink: false },
        { path: '/', expected: 'Ваш постоянный адрес', expires: null, panelUrl: null, showLink: false },
        { path: '/', expected: 'Ваш постоянный адрес', expires: null, panelUrl: '/admin', showLink: true },
        { path: '/', expected: 'Ваш постоянный адрес', expires: null, panelUrl: '/admin', searchPaused: true, showLink: true },
        { path: '/', expected: 'Ваш постоянный адрес', expires: null, panelUrl: '/admin', isAdmin: true, showLink: true },
        { path: '/', expected: 'Ваш временный адрес', expires: '2099-01-01', panelUrl: '/admin', showLink: true },
        { path: '/about', expected: 'Хранение писем', expires: null, panelUrl: null, showLink: false },
        { path: '/help', expected: 'Как получить письмо?', expires: null, panelUrl: null, showLink: false },
        { path: '/about', expected: 'Хранение писем', expires: null, panelUrl: '/admin', showLink: false },
        { path: '/help', expected: 'Как получить письмо?', expires: null, panelUrl: '/admin', showLink: false },
    ]
    for (const { path, expected, expires, panelUrl, isAdmin, showLink, searchPaused } of cases) {
        const app = createSSRApp(layout)
        const pinia = createPinia()
        app.use(pinia)
        app.use(router)
        const store = useEmailStore(pinia)
        store.mailbox = { id: 1, email: 'mail@example.test', expires_at: expires, search_enabled: !searchPaused }
        store.panelUrl = panelUrl
        store.isAdmin = !!isAdmin
        await router.push(path)
        const html = await renderToString(app)
        assert.ok(html.includes(expected) && html.includes('Помощь') && html.includes('О сервисе'))
        assert.equal(html.includes('href="/admin#auto-forwarding"'), path === '/' && expires === null && !!panelUrl && !isAdmin)
        assert.equal(html.includes('href="/admin#q"'), path === '/' && expires === null && !!panelUrl && !isAdmin && !searchPaused)
        if (path === '/' && expires === null) assert.doesNotMatch(html, /<dialog|Сменить адрес/u)
        if (path === '/' && expires !== null) assert.match(html, /Случайный домен/u)
        if (showLink) {
            assert.match(html, /<a\b[^>]*href="\/admin"[^>]*>.*?Вернуться в панель\s*<\/a>/su)
        } else {
            assert.doesNotMatch(html, /href=["']\/admin(?:[/"'?#])|Вернуться в панель|личн(?:ый|ом) кабинет/iu)
        }
    }
})
