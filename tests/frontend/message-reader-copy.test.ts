import assert from 'node:assert/strict'
import { test, type TestContext } from 'node:test'
import { createPinia } from 'pinia'
import { reactive } from 'vue'
import type { EmailMessage, MessageSummary } from '../../resources/js/model/types.ts'
import { useEmailStore } from '../../resources/js/stores/emailStore.ts'
import { loadComponent, loadModule, mountSsrComponent } from './vueFixture.ts'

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

test('switching languages updates the reader without changing the open HTML message', async t => {
    const { setLocale } = await loadModule('/resources/js/locale.ts')
    t.after(() => setLocale('ru'))
    const reader = await mountReader(t)
    const message = reader.props.message!
    reader.props.summary.received_at = '2026-01-15T12:00:00Z'
    message.from = 'Отдел продаж'
    message.html_preview = '<p>Ваш код: 004219</p>'
    message.attachments = [{ filename: 'Счёт.pdf', url: '/files/1', size: 1536, mime: 'application/pdf' }]
    message.forwarding = { available: false, reason: 'blocked_by_filter', content: 'original' }
    reader.state.onVisibleText('Ваш код: 004219', message.html_preview)
    const russian = await reader.html()
    assert.match(russian, /1,5 КБ/)
    const source = russian.match(/srcdoc="[^"]+"/)?.[0]
    assert.ok(source)
    assert.match(source, /&lt;p&gt;Ваш код: 004219&lt;\/p&gt;/)

    setLocale('en')
    const english = await reader.html()
    assert.match(english, /Back to inbox/)
    assert.match(english, /From<\/dt><dd[^>]*>Отдел продаж/)
    assert.match(english, />Вход<\/h3>/)
    assert.match(english, /January/)
    assert.match(english, /Copy code/)
    assert.match(english, /Show plain text/)
    assert.match(english, /title="Message content"/)
    assert.equal(english.match(/srcdoc="[^"]+"/)?.[0], source)
    assert.match(english, /Attachments · 1/)
    assert.match(english, /download="Счёт.pdf"/)
    assert.match(english, /1\.5 KB/)
    assert.match(english, /aria-label="Download"/)
    assert.match(english, /mail filter blocked forwarding/)
})

test('switching languages keeps the copied code and its original feedback timer', async t => {
    const { setLocale } = await loadModule('/resources/js/locale.ts')
    t.after(() => setLocale('ru'))
    const reader = await mountReader(t)
    const pending = reader.state.copyCode()
    reader.writes[0].finish()
    await pending
    setLocale('en')
    const english = await reader.html()
    assert.match(english, /Code copied/)
    assert.match(english, /Ваш код: 004219/)
    assert.equal(reader.timer.mock.callCount(), 1)
    setLocale('ru')
    assert.match(await reader.html(), /Код скопирован/)
})

test('missing headers, loading and retry prompts follow the reader language', async t => {
    const { setLocale } = await loadModule('/resources/js/locale.ts')
    t.after(() => setLocale('ru'))
    setLocale('en')
    const reader = await mountReader(t)
    reader.props.summary.subject = null
    reader.props.message = null
    const loading = await reader.html()
    assert.match(loading, /No subject/)
    assert.match(loading, /Unknown sender/)
    assert.match(loading, /Loading message/)
    reader.props.error = 'Message unavailable'
    assert.match(await reader.html(), /Retry loading message/)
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
