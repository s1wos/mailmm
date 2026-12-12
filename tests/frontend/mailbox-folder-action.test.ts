import assert from 'node:assert/strict'
import { test } from 'node:test'
import { reactive } from 'vue'
import { loadComponent, loadModule, mountSsrComponent } from './vueFixture.ts'

test('a compact folder action translates its accessible name and the current failure in place', async t => {
    const { setLocale, setPanelLocale } = await loadModule('/resources/js/locale.ts')
    t.after(() => { setPanelLocale(false); setLocale('ru') })
    const action = await loadComponent('/resources/js/components/MessageFolderAction.vue')
    t.mock.method(globalThis, 'fetch', () => Response.json({}, { status: 409 }))
    const button = mountSsrComponent<{ submit(): Promise<void> }>(action, {
        id: 37, folder: 'inbox', revision: 4, compact: true, subject: 'Заказ', refresh: async () => false,
    })
    t.after(button.unmount)
    setLocale('en')
    assert.match(await button.html(), /aria-label="Move to trash — Заказ"/)
    await button.state.submit()
    const english = await button.html()
    assert.match(english, /aria-label="Check folder again — Заказ"/)
    assert.match(english, /Could not check the message/)
    setPanelLocale(true)
    assert.match(await button.html(), /Не удалось проверить папку письма/)
    setPanelLocale(false)
    assert.match(await button.html(), /Could not check the message/)
})

test('a conflicted folder write retries only after reading its fresh revision', async t => {
    const action = await loadComponent('/resources/js/components/MessageFolderAction.vue')
    const requests: [string, string, number][] = []
    let reads = 0
    const props = reactive({
        id: 37, folder: 'trash', revision: 4, buttonClass: 'button',
        async refresh() {
            reads++
            if (reads === 1) return false
            props.revision = 5
            return true
        },
    })
    t.mock.method(globalThis, 'fetch', (path: string, options: RequestInit) => {
        requests.push([path, String(options.method), JSON.parse(String(options.body)).expected_reset_revision])
        return requests.length === 1
            ? Response.json({ message_id: 37, folder: 'trash', reset_revision: 5 }, { status: 409 })
            : Response.json({ message_id: 37, folder: 'inbox', reset_revision: 6 })
    })
    const button = mountSsrComponent<{ submit(): Promise<void> }>(action, props)
    t.after(button.unmount)
    await button.state.submit()
    assert.match(await button.html(), /Проверить папку ещё раз/)
    await button.state.submit()
    assert.match(await button.html(), /Вернуть во входящие/)
    assert.equal(requests.length, 1)
    await button.state.submit()
    assert.deepEqual(requests, [
        ['/api/messages/37/trash', 'DELETE', 4],
        ['/api/messages/37/trash', 'DELETE', 5],
    ])
})

for (const stop of ['timeout', 'unmount'] as const) {
    test(`a folder write without AbortSignal.any is cancelled on ${stop}`, async t => {
        const action = await loadComponent('/resources/js/components/MessageFolderAction.vue')
        const nativeAny = AbortSignal.any
        Object.defineProperty(AbortSignal, 'any', { value: undefined })
        t.after(() => Object.defineProperty(AbortSignal, 'any', { value: nativeAny }))
        t.mock.timers.enable({ apis: ['setTimeout'] })

        let signal: AbortSignal | null | undefined
        t.mock.method(globalThis, 'fetch', (path: string, options: RequestInit) => {
            assert.equal(path, '/api/messages/37/trash')
            signal = options.signal
            return new Promise((_, reject) => signal?.addEventListener('abort', () => reject(signal?.reason), { once: true }))
        })
        const button = mountSsrComponent<{ submit(): Promise<void> }>(action, {
            id: 37, folder: 'inbox', revision: 4, refresh: async () => true,
        })
        t.after(button.unmount)
        const pending = button.state.submit()
        assert.ok(signal, 'the folder request received a signal')

        if (stop === 'timeout') {
            t.mock.timers.tick(14_999)
            assert.equal(signal.aborted, false)
            t.mock.timers.tick(1)
        } else button.unmount()

        assert.equal(signal.reason?.name, stop === 'timeout' ? 'TimeoutError' : 'AbortError')
        await pending
    })
}
