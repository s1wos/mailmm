import assert from 'node:assert/strict'
import { test } from 'node:test'
import { setImmediate as flush } from 'node:timers/promises'
import { createMemoryHistory, createRouter } from 'vue-router'
import { ref, shallowReactive, type Plugin, type Ref } from 'vue'
import type { ForwardAvailability } from '../../resources/js/model/types.ts'
import { loadComponent, loadModule, mountSsrComponent } from './vueFixture.ts'

const page = { userId: 17, messageId: 42, readStartedAt: 0, initialForwards: [], availability: { available: true, reason: null, content: 'original' } }
const operation = { id: 'f1', mode: 'manual', status: 'queued', destination: 'reader@example.test',
    request_id: 'first', error_code: null, created_at: '2026-11-24T12:00:00Z', updated_at: '2026-11-24T12:00:00Z' }

async function mount<T extends object>(pageProps: T, ...plugins: Plugin[]) {
    const component = await loadComponent('/resources/js/panel/MessageForwarding.vue')
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/admin/messages/:id', component }] })
    await router.push('/admin/messages/42')
    const props = shallowReactive({ ...pageProps })
    return { props, router, ...mountSsrComponent<{ to: Ref<string>, open: () => Promise<void>, send: () => Promise<void> }>(component, props, router, ...plugins) }
}

test('the forwarding rule status follows the panel domain toggle and reset', async t => {
    const { panelDomainsKey } = await loadModule('/resources/js/panel/domainVisibility.ts')
    const visible = ref(false)
    const component = await loadComponent('/resources/js/panel/ForwardingRuleForm.vue')
    const rule = { status: 'active', version: 1, sending_enabled: true, destination: operation.destination }
    const view = mountSsrComponent(component, { rule, serverTime: '' }, app => { app.provide(panelDomainsKey, visible) })
    t.after(view.unmount)
    assert.match(await view.html(), /reader@<span class="masked-domain" aria-hidden="true"[^>]*>example\.test/)
    visible.value = true
    assert.match(await view.html(), /reader@example\.test/)
    visible.value = false
    assert.doesNotMatch(await view.html(), /reader@example\.test/)
})

test('the panel masks forwarding history while keeping the exact draft recipient readable', async t => {
    const { panelDomainsKey } = await loadModule('/resources/js/panel/domainVisibility.ts')
    const visible = ref(false)
    const card = await mount({ ...page, initialForwards: [{ ...operation, status: 'accepted' }] },
        app => { app.provide(panelDomainsKey, visible) })
    t.after(card.unmount)
    assert.match(await card.html(), /reader@<span class="masked-domain" aria-hidden="true"[^>]*>example\.test/)
    visible.value = true
    assert.match(await card.html(), /reader@example\.test/)
    visible.value = false
    await card.state.open()
    card.state.to.value = 'other@example.test'
    const html = await card.html()
    assert.doesNotMatch(html, /reader@example\.test/)
    assert.match(html, /<input\b[^>]*value="other@example\.test"/)
})

test('an unknown submission leaves server acceptance open and warns against duplicate sends', async t => {
    const card = await mount({ ...page, initialForwards: [{ ...operation, status: 'unknown', error_code: 'submission_unknown' }] })
    t.after(card.unmount)
    const html = await card.html()
    assert.match(html, /принял ли почтовый сервер письмо/)
    assert.match(html, /Уточните у получателя перед повторной отправкой/)
})

test('an open card enables forwarding when a fresh read lifts the pause', async t => {
    const card = await mount({ ...page, availability: { ...page.availability, available: false, reason: 'mode_disabled' as string | null } })
    t.after(card.unmount)
    assert.match(await card.html(), /Ручная пересылка выключена/)

    card.props.availability = page.availability
    await flush()
    assert.match(await card.html(), /id="forward"/)
})

test('a blocked letter explains the filter rejection before opening the form and after a stale form submits', async t => {
    const blocked: ForwardAvailability = { available: false, reason: 'blocked_by_filter', content: 'original' }
    const card = await mount({ ...page, availability: blocked })
    t.after(card.unmount)
    assert.match(await card.html(), /Почтовый фильтр заблокировал пересылку/)
    assert.doesNotMatch(await card.html(), /id="forward"/)

    card.props.availability = { available: true, reason: null, content: 'original' }
    await card.state.open()
    t.mock.method(globalThis, 'fetch', async () => Response.json({ code: 'blocked_by_filter' }, { status: 422 }))
    card.state.to.value = operation.destination
    await card.state.send()
    const html = await card.html()
    assert.match(html, /Почтовый фильтр заблокировал пересылку/)
    assert.doesNotMatch(html, /name="to"|>Отправить</)
})

test('a disabled POST is superseded only by a page read started after the rejection', async t => {
    t.mock.method(globalThis, 'fetch', async () => Response.json({ code: 'mode_disabled' }, { status: 422 }))
    const card = await mount(page)
    t.after(card.unmount)
    card.state.to.value = operation.destination
    await card.state.send()
    card.props.availability = { ...page.availability }
    await flush()
    assert.match(await card.html(), /Ручная пересылка выключена/)

    card.props.readStartedAt = performance.now() + 1
    card.props.availability = { ...page.availability }
    await flush()
    assert.match(await card.html(), /id="forward"/)
})

test('an open card shows a later bounce when its message is refreshed', async t => {
    const accepted = { ...operation, status: 'accepted', error_code: null as string | null }
    const card = await mount({ ...page, initialForwards: [accepted] })
    t.after(card.unmount)
    assert.match(await card.html(), /Передано почтовому серверу/)
    assert.match(await card.html(), /reader@example\.test/)

    card.props.initialForwards = [{ ...accepted, status: 'bounced', error_code: 'permanent_bounce', updated_at: '2026-11-24T13:00:00Z' }]
    await flush()
    const html = await card.html()
    assert.match(html, /Письмо вернулось/)
    assert.match(html, /доставка на этот адрес невозможна/)
    assert.doesNotMatch(html, /Передано почтовому серверу/)
})

test('overlapping page reads preserve a local submission and its latest status', async t => {
    const accepted = { ...operation, status: 'accepted', updated_at: '2026-11-24T12:05:00Z' }
    t.mock.method(globalThis, 'fetch', async () => Response.json({ forward: accepted }, { status: 202 }))
    const card = await mount({ ...page, initialForwards: [] as typeof operation[] })
    t.after(card.unmount)
    card.state.to.value = operation.destination
    await card.state.send()

    // The page request started before the POST and did not see it.
    card.props.initialForwards = []
    await flush()
    assert.match(await card.html(), /Передано почтовому серверу/)

    card.props.initialForwards = [operation]
    await flush()
    assert.match(await card.html(), /Передано почтовому серверу/)

    card.props.readStartedAt = performance.now() + 1
    card.props.initialForwards = []
    await flush()
    assert.doesNotMatch(await card.html(), /reader@example\.test/)
})

test('an overlapping status poll preserves refreshed rows and applies newer bounces', async t => {
    t.mock.timers.enable({ apis: ['setTimeout'] })
    const poll = Promise.withResolvers<Response>()
    const fetch = t.mock.method(globalThis, 'fetch', () => poll.promise)
    const second = { ...operation, id: 'f2', destination: 'second@example.test' }
    const card = await mount({ ...page, initialForwards: [operation, second] })
    t.after(card.unmount)
    t.mock.timers.tick(5_000)
    assert.equal(fetch.mock.callCount(), 1)

    card.props.initialForwards = [
        { ...operation, status: 'bounced', updated_at: '2026-11-24T13:00:00Z' },
        { ...second, status: 'accepted', updated_at: '2026-11-24T13:00:00Z' },
    ]
    await flush()
    poll.resolve(Response.json({ forwards: [{ ...second, status: 'bounced', updated_at: '2026-11-24T14:00:00Z' }] }))
    await flush()
    assert.equal((await card.html()).match(/Письмо вернулось/g)?.length, 2)
    t.mock.timers.tick(10_000)
    assert.equal(fetch.mock.callCount(), 1)
})

test('a retried POST for an older forward cannot displace the tenth newer operation', async t => {
    const old = { ...operation, status: 'accepted' }
    const recent = Array.from({ length: 10 }, (_, i) => ({
        ...old, id: 'new-' + i, destination: 'new-' + i + '@example.test', created_at: '2026-11-25T12:00:00Z',
    }))
    t.mock.method(globalThis, 'fetch', async () => Response.json({ forward: old }, { status: 202 }))
    const card = await mount({ ...page, initialForwards: [] as typeof operation[] })
    t.after(card.unmount)
    card.state.to.value = operation.destination
    await card.state.send()
    card.props.initialForwards = recent
    await flush()
    const html = await card.html()
    assert.equal((html.match(/new-\d@example\.test/g) ?? []).length, 10)
    assert.doesNotMatch(html, /reader@example\.test/)
})

test('following the public action on an already open card expands the recipient field at the hash target', async t => {
    const card = await mount(page)
    t.after(card.unmount)
    assert.doesNotMatch(await card.html(), /name="to"/)
    await card.router.push('/admin/messages/42#forward')
    await flush()
    const html = await card.html()
    assert.match(html, /<input\b(?=[^>]*id="forward")(?=[^>]*name="to")(?=[^>]*inputmode="email")[^>]*>/)
    assert.match(html, /«От кого» получатель увидит адрес исходного отправителя/)
    assert.match(html, /Если оригинал недоступен или в нём нет корректного адреса отправителя, копия придёт с адреса MailMM/)
})

test('the archive form describes the stored copy and accepts the chosen recipient', async t => {
    const card = await mount({ ...page, availability: { available: true, reason: null, content: 'archive' } })
    t.after(card.unmount)
    await card.state.open()
    const html = await card.html()
    assert.match(html, /с адреса MailMM/)
    assert.match(html, /ответить автору/i)
    assert.match(html, /текст письма и сохранённые вложения/i)
    assert.doesNotMatch(html, /исходным оформлением|встроенными изображениями/)
    t.mock.method(globalThis, 'fetch', async (_path: string, options: RequestInit) => {
        const { to, request_id } = JSON.parse(String(options.body))
        assert.equal(to, operation.destination)
        return Response.json({ forward: { ...operation, request_id, status: 'accepted' } }, { status: 202 })
    })
    card.state.to.value = operation.destination
    await card.state.send()
    assert.match(await card.html(), /Передано почтовому серверу/)
})

test('a lost POST response keeps its UUID across a reload and only the initiating account can resume it', async t => {
    const records = new Map<string, string>()
    const storage = { getItem: (k: string) => records.get(k) ?? null, setItem: (k: string, v: string) => records.set(k, v),
        removeItem: (k: string) => records.delete(k) }
    Object.defineProperty(globalThis, 'window', { value: Object.assign(new EventTarget(), { sessionStorage: storage }), configurable: true })
    t.after(() => { Reflect.deleteProperty(globalThis, 'window') })
    const sent: { to: string, request_id: string }[] = []
    t.mock.method(globalThis, 'fetch', async (path: string, options: RequestInit) => {
        if (path === '/admin/messages/42/forwards?ids%5B%5D=f1') {
            return Response.json({ forwards: [{ ...operation, request_id: sent[0].request_id }] })
        }
        assert.equal(path, '/admin/messages/42/forwards')
        assert.equal(options.method, 'POST')
        const body = JSON.parse(String(options.body))
        sent.push(body)
        if (sent.length === 1) throw new TypeError('connection lost')
        return Response.json({ forward: { ...operation, request_id: body.request_id } }, { status: 202 })
    })
    const first = await mount(page)
    t.after(first.unmount)
    await first.state.open()
    first.state.to.value = operation.destination
    await Promise.all([first.state.send(), first.state.send()])
    assert.equal(sent.length, 1)
    assert.match(sent[0].request_id, /^[a-f0-9-]{36}$/)
    assert.match(await first.html(), /Повторить запрос/)
    first.unmount()

    const other = await mount({ ...page, userId: 18 })
    assert.doesNotMatch(await other.html(), /reader@example\.test|Повторить запрос/)
    other.unmount()
    // Availability now blocks new operations, but the earlier POST may already have succeeded.
    const recovered = await mount({ ...page, availability: { ...page.availability, available: false, reason: 'blocked_by_filter' } })
    t.after(recovered.unmount)
    assert.match(await recovered.html(), /reader@example\.test/)
    await recovered.state.send()
    assert.deepEqual(sent[1], sent[0])
    assert.equal(records.size, 0)
    assert.match(await recovered.html(), /В очереди/)
    assert.doesNotMatch(await recovered.html(), /id="forward"|name="to"/)
})

test('a new forward is sent and polled without AbortSignal.any', async t => {
    const nativeAny = AbortSignal.any
    Object.defineProperty(AbortSignal, 'any', { value: undefined })
    t.after(() => Object.defineProperty(AbortSignal, 'any', { value: nativeAny }))
    t.mock.timers.enable({ apis: ['Date', 'setTimeout'] })
    const requests: string[] = []
    t.mock.method(globalThis, 'fetch', async (path: string, options: RequestInit) => {
        if (options.method === 'POST') return Response.json({ forward: operation }, { status: 202 })
        requests.push(path)
        return Response.json({ forwards: [{ ...operation, status: requests.length === 6 ? 'accepted' : 'preparing' }] })
    })
    const card = await mount(page)
    t.after(card.unmount)
    card.state.to.value = operation.destination
    await card.state.send()
    await flush()
    assert.deepEqual(requests, ['/admin/messages/42/forwards?ids%5B%5D=f1'])
    assert.match(await card.html(), /Подготовка письма/)

    for (let i = 0; i < 4; i++) {
        t.mock.timers.tick(500)
        await flush()
    }
    assert.equal(requests.length, 5)

    t.mock.timers.tick(4_999)
    await flush()
    assert.equal(requests.length, 5)
    t.mock.timers.tick(1)
    await flush()
    assert.equal(requests.length, 6)
    assert.match(await card.html(), /Передано почтовому серверу/)
})

test('one poll refreshes several pending operations without retrying a disappeared operation', async t => {
    t.mock.timers.enable({ apis: ['setTimeout'] })
    const requests: string[] = []
    const missing = { ...operation, id: 'f2', destination: 'missing@example.test', status: 'preparing' }
    const automatic = { ...operation, id: 'f3', mode: 'auto', status: 'submitting' }
    const terminal = { ...operation, id: 'f4', status: 'failed' }
    t.mock.method(globalThis, 'fetch', async (path: string, options: RequestInit) => {
        requests.push(path)
        assert.equal(new Headers(options.headers).get('X-Panel-User'), '17')
        return Response.json({ forwards: [{ ...operation, status: 'accepted' }, { ...automatic, status: 'cancelled' }] })
    })
    const card = await mount({ ...page, initialForwards: [operation, missing, automatic, terminal] })
    t.after(card.unmount)
    t.mock.timers.tick(10_000)
    await flush()
    assert.deepEqual(requests, ['/admin/messages/42/forwards?ids%5B%5D=f1&ids%5B%5D=f2&ids%5B%5D=f3'])
    const html = await card.html()
    assert.match(html, /Передано почтовому серверу/)
    assert.match(html, /Отменено/)
    assert.match(html, /Ошибка отправки/)
    assert.doesNotMatch(html, /missing@example\.test|Не удалось обновить статус/)
    t.mock.timers.tick(10_000)
    await flush()
    assert.equal(requests.length, 1)
})
