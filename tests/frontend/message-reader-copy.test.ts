import assert from 'node:assert/strict'
import { test, type TestContext } from 'node:test'
import { createPinia } from 'pinia'
import { reactive } from 'vue'
import type { EmailMessage, MessageSummary } from '../../resources/js/model/types.ts'
import { useEmailStore } from '../../resources/js/stores/emailStore.ts'
import { loadComponent, mountSsrComponent } from './vueFixture.ts'

function letter(id: number, text: string): EmailMessage & MessageSummary {
    return {
        id, subject: 'Вход', from: null, received_at: '2026-01-01', expires_at: '2027-01-01',
        has_attachments: false, attachments: [], body_text: text, html_preview: null,
    }
}

async function mountReader(t: TestContext) {
    const Reader = await loadComponent('/resources/js/components/MessageReader.vue')
    const writes: { text: string, finish: () => void }[] = []
    t.mock.getter(globalThis, 'navigator', () => ({ clipboard: { writeText(text: string) {
        const write = Promise.withResolvers<void>()
        writes.push({ text, finish: write.resolve })
        return write.promise
    } } } as Navigator))
    const timer = t.mock.fn(() => 1)
    Object.assign(globalThis, { window: { setTimeout: timer, location: { origin: 'http://localhost' } } })
    const pinia = createPinia()
    const store = useEmailStore(pinia)
    store.mailbox = { id: 1, email: 'first@mail.test', expires_at: '2027-01-01' }
    const first = letter(1, 'Ваш код: 004219')
    const props = reactive<{ summary: MessageSummary, message: EmailMessage | null, error: string }>({
        summary: first, message: first, error: '',
    })
    const reader = mountSsrComponent<{
        copyCode: () => Promise<void>, onVisibleText: (text: string, html: string) => void,
    }>(Reader, props, pinia)
    t.after(() => { reader.unmount(); Reflect.deleteProperty(globalThis, 'window') })
    return { ...reader, props, store, writes, timer }
}

test('the reader waits for matching details and rendered HTML from the current letter', async t => {
    const reader = await mountReader(t)
    const second = { ...letter(2, 'Синтезированный текст'), html_preview: '<p>Вход</p>', subject: 'Ваш код: 004219' }
    reader.props.summary = second
    assert.doesNotMatch(await reader.html(), /Скопировать код/u)
    reader.props.message = second
    reader.state.onVisibleText('Ваш код: 004219', '<p>Предыдущее письмо</p>')
    assert.doesNotMatch(await reader.html(), /Скопировать код/u)
    reader.state.onVisibleText('Ваш код: 004219', second.html_preview)
    assert.match(await reader.html(), /Скопировать код/u)
    reader.props.message.alternative_text = 'Ваш код: 661234'
    assert.doesNotMatch(await reader.html(), /Скопировать код/u)
    reader.props.message.alternative_text = null
    reader.store.mailbox!.expires_at = null
    assert.doesNotMatch(await reader.html(), /Скопировать код/u)
})

test('the public reader explains why forwarding is blocked for this letter', async t => {
    const reader = await mountReader(t)
    reader.props.message!.forwarding = { available: false, reason: 'blocked_by_filter', content: 'original' }
    const html = await reader.html()
    assert.match(html, /Почтовый фильтр заблокировал пересылку/)
    assert.doesNotMatch(html, /#forward/)
})

test('copy feedback belongs to the current message and mailbox even when their codes match', async t => {
    const reader = await mountReader(t)
    const old = reader.state.copyCode()
    const second = letter(2, 'Ваш код: 004219')
    reader.props.summary = second
    reader.props.message = second
    const current = reader.state.copyCode()
    assert.deepEqual(reader.writes.map(write => write.text), ['004219', '004219'])
    reader.writes[0].finish()
    await old
    assert.doesNotMatch(await reader.html(), /Код скопирован/u)
    assert.equal(reader.timer.mock.callCount(), 0)
    reader.writes[1].finish()
    await current
    assert.match(await reader.html(), /Код скопирован/u)
    assert.equal(reader.timer.mock.callCount(), 1)
    const cancel = t.mock.method(globalThis, 'clearTimeout')
    reader.store.mailbox = { id: 2, email: 'second@mail.test', expires_at: '2027-01-01' }
    assert.doesNotMatch(await reader.html(), /Код скопирован/u)
    assert.ok(cancel.mock.calls.some(call => Number(call.arguments[0]) === 1))
})

test('unmounting the reader ignores a late clipboard success', async t => {
    const reader = await mountReader(t)
    const pending = reader.state.copyCode()
    reader.unmount()
    reader.writes[0].finish()
    await pending
    assert.equal(reader.timer.mock.callCount(), 0)
})
