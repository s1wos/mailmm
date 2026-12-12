import assert from 'node:assert/strict'
import { test, type TestContext } from 'node:test'
import { loadComponent, mountSsrComponent } from './vueFixture.ts'

async function lookup(t: TestContext) {
    const Check = await loadComponent('/resources/js/panel/DomainMxCheck.vue')
    const view = mountSsrComponent<{ check(): Promise<void> }>(Check, { domainId: 7 })
    t.after(view.unmount)
    return view
}

test('an explicit MX check requests only the saved domain and displays priorities with a delivery caveat', async t => {
    const request = t.mock.method(globalThis, 'fetch', async (path: string, options: RequestInit) => {
        assert.equal(path, '/admin/settings/domains/7/mx')
        assert.equal(options.method, 'POST')
        assert.equal(options.body, undefined)
        return Response.json({ status: 'matched', records: [{ priority: 10, target: 'mx.example.test' }] })
    })
    const view = await lookup(t)
    assert.match(await view.html(), /Проверить MX/)
    assert.equal(request.mock.callCount(), 0)
    const inFlight = view.state.check()
    await view.state.check()
    await inFlight
    assert.equal(request.mock.callCount(), 1)
    const html = await view.html()
    assert.match(html, /10 mx\.example\.test/)
    assert.match(html, /Сервер MailMM найден/)
    assert.match(html, /не подтверждает доставку/)
})

test('a failed retry clears previous MX records and indicates a rate limit', async t => {
    let attempt = 0
    t.mock.method(globalThis, 'fetch', async () => ++attempt === 1
        ? Response.json({ status: 'different', records: [{ priority: 20, target: 'other.test' }] })
        : Response.json({}, { status: 429 }))
    const view = await lookup(t)
    await view.state.check()
    assert.match(await view.html(), /20 other\.test/)
    await view.state.check()
    const html = await view.html()
    assert.doesNotMatch(html, /other\.test/)
    assert.match(html, /Слишком много запросов/)
})

test('an explicit null MX is distinct from no MX or a DNS failure', async t => {
    const answers = [
        Response.json({ status: 'null_mx', records: [{ priority: 0, target: '.' }] }),
        Response.json({ status: 'missing', records: [] }),
        Response.json({ code: 'mx_lookup_failed' }, { status: 503 }),
    ]
    t.mock.method(globalThis, 'fetch', async () => answers.shift()!)
    const view = await lookup(t)
    await view.state.check()
    assert.match(await view.html(), /Домен не принимает почту/)
    await view.state.check()
    assert.match(await view.html(), /MX-записи не найдены/)
    await view.state.check()
    assert.match(await view.html(), /Не удалось проверить MX/)
})
