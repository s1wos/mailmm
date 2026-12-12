import assert from 'node:assert/strict'
import { test, type TestContext } from 'node:test'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { createMemoryHistory, createRouter } from 'vue-router'
import type { SettingsPage } from '../../resources/js/panel/types.ts'
import { loadComponent, mountSsrComponent } from './vueFixture.ts'

const page: SettingsPage = {
    screen: 'settings',
    user: { id: 1, email: 'admin@example.test', is_admin: true },
    domains: [
        { id: 1, name: 'active.test', issuance_enabled: true, reject_unknown: false },
        { id: 2, name: 'receive-only.test', issuance_enabled: false, reject_unknown: true },
    ],
    guestIssuanceEnabled: true,
    mxHost: 'mx.example.test',
}

async function settingsRouter() {
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:path(.*)', component: {} }] })
    await router.push('/admin/settings')
    return router
}

test('manual archive search is available before the first domain is saved', async () => {
    const Settings = await loadComponent('/resources/js/panel/Settings.vue')
    const html = await renderToString(createSSRApp(Settings, { page: { ...page, domains: [] } }).use(await settingsRouter()))
    const firstControl = html.match(/<(?:a|summary|button|input)\b[^>]*>/)?.[0] ?? ''
    assert.match(firstControl, /href="\/admin\/archive\?delivery=all"/)
})

test('settings offer a delivery check for each saved domain before or after enabling issuance', async () => {
    const Settings = await loadComponent('/resources/js/panel/Settings.vue')
    const html = await renderToString(createSSRApp(Settings, { page }).use(await settingsRouter()))
    const rows = Array.from(html.matchAll(/<li\b[^>]*>(.*?)<\/li>/gs), match => match[1])
    assert.equal(rows.length, 2)
    for (const row of rows) assert.match(row, /Проверить MX/)
    assert.match(rows[0], /Проверить приём на active\.test/)
    assert.match(rows[1], /Проверить приём на receive-only\.test/)
    assert.match(rows[1], /Включить выдачу на receive-only\.test/)
    const controls = rows.map(row => row.match(/<input\b(?=[^>]*name="reject_unknown")(?=[^>]*type="checkbox")[^>]*>/)?.[0] ?? '')
    assert.match(controls[0], /aria-label="Отклонять письма на несуществующие адреса на active\.test"/)
    assert.doesNotMatch(controls[0], /\bchecked\b/)
    assert.match(controls[1], /\bchecked\b/)
    assert.doesNotMatch(html, /recipient=/)
})

async function deliveryCheck(t: TestContext, domain: string) {
    const Delivery = await loadComponent('/resources/js/panel/DomainDelivery.vue')
    const view = mountSsrComponent<{ generate(): Promise<void>, copy(): Promise<void> }>(Delivery, { domain, domainId: 17 }, await settingsRouter())
    t.after(view.unmount)
    return view
}

function archiveRecipient(html: string) {
    const href = html.match(/href="([^"]+)"/)?.[1]
    assert.ok(href, 'the test address has a link to the archive')
    const url = new URL(href, 'https://panel.test')
    const address = html.match(/>([a-z0-9_-]+@[a-z0-9.-]+)</)?.[1]
    assert.ok(address, 'the test address is visible')
    assert.equal(url.origin + url.pathname, 'https://panel.test/admin/archive')
    assert.deepEqual([...url.searchParams], [['recipient', address]])
    return address
}

function registered(recipient: string, lifetime = 1800000) {
    const serverTime = '2026-12-12T12:00:00Z'
    return Response.json({ recipient, serverTime, expires_at: new Date(Date.parse(serverTime) + lifetime).toISOString() })
}

test('the delivery check links only to the recipient registered for this domain', async t => {
    const view = await deliveryCheck(t, 'receive-only.test')
    const addresses = ['_abc234@receive-only.test', '_def567@receive-only.test']
    const fetch = t.mock.method(globalThis, 'fetch', async () => registered(addresses.shift()!))
    assert.doesNotMatch(await view.html(), /@receive-only\.test/)
    assert.equal(fetch.mock.callCount(), 0)
    await view.state.generate()
    assert.equal(archiveRecipient(await view.html()), '_abc234@receive-only.test')
    await view.state.generate()
    assert.equal(archiveRecipient(await view.html()), '_def567@receive-only.test')
    assert.equal(fetch.mock.callCount(), 2)
    const [path, options] = fetch.mock.calls[0].arguments
    assert.equal(path, '/admin/settings/domains/17/checks')
    assert.equal(options?.method, 'POST')
})

const longestDomain = 'a'.repeat(63) + '.' + 'b'.repeat(63) + '.' + 'c'.repeat(63) + '.' + 'd'.repeat(60)

test('a 252-byte domain has only the reserved address and no regeneration button', async t => {
    const view = await deliveryCheck(t, longestDomain)
    t.mock.method(globalThis, 'fetch', async () => registered('_@' + longestDomain))
    await view.state.generate()
    const html = await view.html()
    assert.equal(archiveRecipient(html), '_@' + longestDomain)
    assert.doesNotMatch(html, /Другой адрес/)
    assert.match(html, /Скопировать/)
})

test('a failed registration offers retry and repeated clicks do not issue overlapping checks', async t => {
    const view = await deliveryCheck(t, 'active.test')
    const pending = Promise.withResolvers<Response>()
    const fetch = t.mock.method(globalThis, 'fetch', () => pending.promise)
    const attempt = view.state.generate()
    await view.state.generate()
    assert.equal(fetch.mock.callCount(), 1)
    assert.doesNotMatch(await view.html(), /recipient=/)
    pending.resolve(new Response(null, { status: 429 }))
    await attempt
    const html = await view.html()
    assert.match(html, /role="alert"/)
    assert.match(html, /Повторить/)
    assert.doesNotMatch(html, /recipient=/)
    fetch.mock.mockImplementation(async () => registered('_approved@active.test'))
    await view.state.generate()
    assert.equal(archiveRecipient(await view.html()), '_approved@active.test')
    assert.doesNotMatch(await view.html(), /role="alert"/)
})

test('the check lasts until server expiry even when the computer clock is an hour fast', async t => {
    t.mock.timers.enable({ apis: ['Date', 'setTimeout'], now: Date.parse('2026-12-12T13:00:00Z') })
    const view = await deliveryCheck(t, longestDomain)
    t.mock.method(globalThis, 'fetch', async () => registered('_@' + longestDomain, 1000))
    await view.state.generate()
    t.mock.timers.tick(999)
    assert.match(await view.html(), /Скопировать/)
    t.mock.timers.tick(1)
    const html = await view.html()
    assert.equal(archiveRecipient(html), '_@' + longestDomain)
    assert.doesNotMatch(html, /Скопировать/)
    assert.match(html, /Продлить/)
})

test('copy writes the displayed recipient and a new address clears the confirmation', async t => {
    const view = await deliveryCheck(t, 'active.test')
    const writes: string[] = []
    t.mock.getter(globalThis, 'navigator', () => ({
        clipboard: { async writeText(address: string) { writes.push(address) } },
    } as Navigator))
    Object.assign(globalThis, { window: { setTimeout } })
    t.after(() => { Reflect.deleteProperty(globalThis, 'window') })

    const addresses = ['_a@active.test', '_b@active.test']
    t.mock.method(globalThis, 'fetch', async () => registered(addresses.shift()!))
    await view.state.generate()
    const html = await view.html()
    assert.match(html, /Скопировать/)
    assert.deepEqual(writes, [])
    await view.state.copy()
    assert.deepEqual(writes, [archiveRecipient(html)])
    assert.match(await view.html(), /Адрес скопирован/)
    await view.state.generate()
    assert.doesNotMatch(await view.html(), /Адрес скопирован/)
})
