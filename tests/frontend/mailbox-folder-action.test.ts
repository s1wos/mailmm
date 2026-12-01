import assert from 'node:assert/strict'
import { test } from 'node:test'
import { reactive } from 'vue'
import { loadComponent, mountSsrComponent } from './vueFixture.ts'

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
