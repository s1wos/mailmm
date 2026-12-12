import assert from 'node:assert/strict'
import { test, type TestContext } from 'node:test'
import { createPinia } from 'pinia'
import { createSSRApp, nextTick, shallowRef } from 'vue'
import { renderToString, type SSRContext } from 'vue/server-renderer'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useEmailStore } from '../../resources/js/stores/emailStore.ts'
import { loadComponent, loadModule, mountSsrComponent } from './vueFixture.ts'

async function mountWarning(t: TestContext) {
    const { setLocale } = await loadModule('/resources/js/locale.ts')
    const { MailboxError } = await loadModule('/resources/js/i18n/mailboxErrors.ts')
    const component = await loadComponent('/resources/js/components/MailboxWarning.vue')
    const cause = shallowRef<Error | null>(new MailboxError('missing'))
    const props = { get message() { return cause.value?.message ?? '' } }
    t.mock.timers.enable({ apis: ['setTimeout'] })
    Object.assign(globalThis, { window: { setTimeout, clearTimeout } })
    const warning = mountSsrComponent<{ dismiss(): void }>(component, props)
    t.after(() => {
        warning.unmount()
        Reflect.deleteProperty(globalThis, 'window')
        setLocale('ru')
    })
    async function notifications() {
        await nextTick()
        const context: SSRContext = {}
        await renderToString(createSSRApp({ ...component, setup: () => warning.state }, props), context)
        return context.teleports?.['#mailbox-warnings'] ?? ''
    }
    return { cause, setLocale, dismiss: warning.state.dismiss, notifications }
}

test('switching language keeps a dismissed warning closed until a new error arrives', async t => {
    const warning = await mountWarning(t)
    assert.match(await warning.notifications(), /Письмо больше недоступно/)
    warning.dismiss()
    assert.equal(await warning.notifications(), '')
    warning.setLocale('en')
    assert.equal(await warning.notifications(), '')
    warning.cause.value = new Error('Another error')
    assert.match(await warning.notifications(), /Another error/)
})

test('translating a visible warning keeps its original five-second deadline', async t => {
    const warning = await mountWarning(t)
    t.mock.timers.tick(4000)
    warning.setLocale('en')
    assert.match(await warning.notifications(), /This message is no longer available/)
    t.mock.timers.tick(999)
    assert.match(await warning.notifications(), /role="alert"/)
    t.mock.timers.tick(1)
    assert.equal(await warning.notifications(), '')
    warning.setLocale('ru')
    assert.equal(await warning.notifications(), '')
})

test('a replacement warning and a repeated error after a clear each get five seconds', async t => {
    const warning = await mountWarning(t)
    t.mock.timers.tick(4000)
    warning.cause.value = new Error('Replacement')
    assert.match(await warning.notifications(), /Replacement/)
    t.mock.timers.tick(4999)
    assert.match(await warning.notifications(), /Replacement/)
    t.mock.timers.tick(1)
    assert.equal(await warning.notifications(), '')
    warning.cause.value = null
    await nextTick()
    warning.cause.value = new Error('Replacement')
    assert.match(await warning.notifications(), /Replacement/)
    t.mock.timers.tick(5000)
    assert.equal(await warning.notifications(), '')
})

test('the warning localizes its close button and displays the message supplied by the store', async t => {
    const { setLocale } = await loadModule('/resources/js/locale.ts')
    t.after(() => setLocale('ru'))
    setLocale('en')
    const warning = await loadComponent('/resources/js/components/MailboxWarning.vue')
    const context: SSRContext = {}
    await renderToString(createSSRApp(warning, { message: 'Message unavailable' }), context)
    const notifications = context.teleports?.['#mailbox-warnings'] ?? ''
    assert.match(notifications, /role="alert"[^>]*>Message unavailable</)
    assert.match(notifications, /aria-label="Close warning"/)
})

test('a rejected address change shows one warning outside the mailbox layout', async (t) => {
    t.mock.getter(globalThis, 'navigator', () => ({ onLine: true }) as Navigator)
    const home = await loadComponent('/resources/js/pages/Home.vue')
    const app = createSSRApp(home)
    const pinia = createPinia()
    app.use(pinia)
    app.use(createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: home }] }))
    const store = useEmailStore(pinia)
    const quotaMessage = 'Лимит выдачи адресов исчерпан. Повторите позже.'
    store.mailbox = { id: 1, email: 'guest@mail.test', expires_at: '2099-01-02T00:00:00Z' }
    store.checkedAt = Date.now()
    store.rotationError = quotaMessage

    const context: SSRContext = {}
    const mailbox = await renderToString(app, context)
    const notifications = Object.values(context.teleports ?? {}).join('')
    assert.ok(!mailbox.includes(quotaMessage), 'the warning must not expand the mailbox layout')
    assert.equal(notifications.split(quotaMessage).length - 1, 1)
    assert.match(notifications, /Текущий адрес доступен/u)
    assert.match(notifications, /role="alert"/u)
})
