import assert from 'node:assert/strict'
import { test, type TestContext } from 'node:test'
import { createPinia } from 'pinia'
import { nextTick, type Ref } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useEmailStore } from '../../resources/js/stores/emailStore.ts'
import { loadComponent, loadModule, mountSsrComponent } from './vueFixture.ts'

const now = Date.parse('2026-12-12T12:00:00Z')
const expires = '2026-12-12T13:05:00Z'

async function mountCard(t: TestContext, expiresAt: string | null = null) {
    const Card = await loadComponent('/resources/js/components/AddressCard.vue')
    const writes: { address: string, finish: () => void }[] = []
    t.mock.getter(globalThis, 'navigator', () => ({ clipboard: { writeText(address: string) {
        const write = Promise.withResolvers<void>()
        writes.push({ address, finish: write.resolve })
        return write.promise
    } } } as Navigator))
    const feedbackTimer = t.mock.fn(() => 1)
    Object.assign(globalThis, { window: { setTimeout: feedbackTimer } })
    const pinia = createPinia()
    const store = useEmailStore(pinia)
    store.mailbox = { id: 1, email: 'first@mail.test', expires_at: expiresAt }
    const router = createRouter({ history: createMemoryHistory(), routes: [] })
    const { state, html, unmount } = mountSsrComponent<{
        copyAddress: () => Promise<void> | undefined
        domain: Ref<string>
        openRotation: () => void
    }>(Card, { now }, pinia, router)
    t.after(() => { unmount(); Reflect.deleteProperty(globalThis, 'window') })
    return { state, copy: state.copyAddress, html, writes, feedbackTimer, store, unmount }
}

for (const expiresAt of [null, expires]) {
    test(`a ${expiresAt ? 'temporary' : 'permanent'} address is shown and copied in full without a domain toggle`, async t => {
        const card = await mountCard(t, expiresAt)
        const html = await card.html()
        assert.match(html, /aria-label="Скопировать адрес first@mail\.test"/u)
        assert.doesNotMatch(html, /(?:Показать|Скрыть) домен/u)
        const address = html.match(/<button[^>]*class="address-value address-copy"[^>]*>(.*?)<\/button>/s)?.[1]
        assert.ok(address)
        assert.equal(address.replace(/<[^>]*>/g, ''), 'first@mail.test')
        assert.doesNotMatch(address, /aria-hidden="true"|is-hidden/)

        const pending = card.copy()
        assert.equal(card.writes[0].address, 'first@mail.test')
        card.writes[0].finish()
        await pending
        assert.match(await card.html(), /aria-label="Скопировать адрес first@mail\.test"/u)
    })
}

test('the domain picker defaults to random and only shows numbered choices before issuance', async t => {
    const { state, html, store } = await mountCard(t, expires)
    store.domainOptions = [
        { domain: '12', formats: ['random'] },
        { domain: '42', formats: ['random', 'words'] },
    ]
    t.mock.method(store, 'loadOptions', async () => {})
    state.openRotation()
    const masked = await html()
    assert.match(masked, /<option[^>]*value=""[^>]*selected[^>]*>Случайный домен<\/option>/u)
    assert.match(masked, /<option[^>]*value="12"[^>]*>Домен 1<\/option>/u)
    assert.match(masked, /<option[^>]*value="42"[^>]*>Домен 2<\/option>/u)
    assert.doesNotMatch(masked, /(?:Показать|Скрыть) домен/u)

    state.domain.value = '12'
    assert.doesNotMatch(await html(), /Два английских слова/u)
    state.domain.value = '42'
    const selected = await html()
    assert.match(selected, /<option[^>]*value="42"[^>]*selected[^>]*>Домен 2<\/option>/u)
    assert.match(selected, /Два английских слова/u)

    store.mailbox = { id: 2, email: 'second@next.test', expires_at: expires }
    await nextTick()
    state.openRotation()
    const replacement = await html()
    assert.match(replacement, /aria-label="Скопировать адрес second@next\.test"/u)
    assert.match(replacement, /<option[^>]*value=""[^>]*selected[^>]*>Случайный домен<\/option>/u)
    assert.doesNotMatch(replacement, /<dialog\b.*next\.test/s)
})

test('a newly issued mailbox shows at most 24 hours when the first clock tick lags behind issuance', async t => {
    const { html } = await mountCard(t, '2026-12-13T12:00:01Z')
    assert.match(await html(), /24 ч 00 мин/u)
})

test('switching languages translates both address types, the remaining time and the domain picker in place', async t => {
    const { setLocale } = await loadModule('/resources/js/locale.ts')
    t.after(() => setLocale('ru'))
    const { html, store } = await mountCard(t, expires)
    store.domainOptions = [{ domain: '12', formats: ['random', 'words'] }]
    assert.match(await html(), /1 ч 05 мин/u)
    setLocale('en')
    const temporary = await html()
    assert.match(temporary, /Your temporary address/)
    assert.match(temporary, /aria-label="Copy address first@mail\.test"/)
    assert.doesNotMatch(temporary, /(?:Show|Hide) domain/)
    assert.match(temporary, /1 h 05 min/)
    assert.match(temporary, /Dec/)
    assert.match(temporary, /Change address\?/)
    assert.match(temporary, />Domain 1<\/option>/)
    assert.doesNotMatch(temporary, /[А-Яа-яЁё]/u)

    setLocale('ru')
    const restored = await html()
    assert.match(restored, /aria-label="Скопировать адрес first@mail\.test"/u)
    assert.match(restored, /1 ч 05 мин/u)
    setLocale('en')
    store.mailbox = { id: 2, email: 'owner@mail.test', expires_at: null }
    await nextTick()
    const permanent = await html()
    assert.match(permanent, /Your permanent address/)
    assert.match(permanent, /aria-label="Copy address owner@mail\.test"/)
    assert.doesNotMatch(permanent, /(?:Show|Hide) domain/)
    assert.doesNotMatch(permanent, /[А-Яа-яЁё]/u)
})

test('a pending clipboard write for the previous address cannot lock or confirm the new address', async t => {
    const card = await mountCard(t)
    const oldWrite = card.copy()
    card.store.mailbox = { id: 2, email: 'second@mail.test', expires_at: null }
    await nextTick()
    const newWrite = card.copy()
    assert.deepEqual(card.writes.map(write => write.address), ['first@mail.test', 'second@mail.test'])
    card.writes[0].finish()
    await oldWrite
    assert.doesNotMatch(await card.html(), /Адрес скопирован/u)
    assert.equal(card.feedbackTimer.mock.callCount(), 0)
    card.writes[1].finish()
    await newWrite
    assert.match(await card.html(), /Адрес скопирован/u)
    assert.equal(card.feedbackTimer.mock.callCount(), 1)
})

test('leaving the address card while copying prevents late success feedback and timers', async t => {
    const card = await mountCard(t)
    const pending = card.copy()
    assert.equal(card.writes.length, 1)
    card.unmount()
    card.writes[0].finish()
    await pending
    assert.equal(card.feedbackTimer.mock.callCount(), 0)
})
