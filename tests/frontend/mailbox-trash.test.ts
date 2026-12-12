import assert from 'node:assert/strict'
import { beforeEach, test } from 'node:test'
import { createPinia, setActivePinia } from 'pinia'
import { SocketError } from '../../resources/js/mailboxSocket.ts'
import { useEmailStore } from '../../resources/js/stores/emailStore.ts'

const box = { id: 1, email: 'owner@example.test', expires_at: null, can_manage_trash: true }
const row = (id: number) => ({
    id, subject: String(id), from: null, received_at: '2026-01-01', expires_at: '2099-01-01', has_attachments: false,
})
const page = (ids: number[], next: string | null, epoch: number) => ({
    data: ids.map(row), meta: { next_cursor: next, reset_revision: epoch },
})
const headers = (snapshot: string) => ({ 'X-Mailbox-Id': '1', 'X-Inbox-Snapshot': snapshot })
beforeEach(() => setActivePinia(createPinia()))

test('an obsolete second HTTP page causes a fresh read and closes a trashed letter', async t => {
    let moved = false
    const requests: string[] = []
    t.mock.method(globalThis, 'fetch', (url: string, options: RequestInit) => {
        requests.push(url)
        const snapshot = moved ? 'new' : 'old'
        if (url === '/api/email') return Response.json({ data: box }, { headers: headers(snapshot) })
        if (url === '/api/messages/4') return Response.json({ data: { ...row(4), attachments: [] } }, { headers: headers(snapshot) })
        if (url.includes('?')) {
            assert.equal(new Headers(options.headers).get('X-Inbox-Until'), 'old')
            moved = true
            return Response.json({ code: 'inbox_reset_required' }, { status: 409 })
        }
        return Response.json(page(moved ? [3, 2] : [4, 3], 'older', moved ? 1 : 0), { headers: headers(snapshot) })
    })
    const store = useEmailStore()
    await store.refresh()
    await store.openMessage(4)
    await store.loadMore()
    await store.refresh()
    assert.deepEqual(requests.slice(-3), ['/api/messages?cursor=older', '/api/email', '/api/messages'])
    assert.deepEqual(store.messages.map(row => row.id), [3, 2])
    assert.equal(store.selectedId, null)
})

test('a folder notification invalidates an in-flight delta once and reconnect reads the full window', async t => {
    t.mock.method(globalThis, 'fetch', (url: string) => {
        if (url === '/api/email') return Response.json({ data: box }, { headers: headers('old') })
        return Response.json(url.includes('?') ? page([1], null, 0) : page([3, 2], 'older', 0), { headers: headers('old') })
    })
    const store = useEmailStore()
    await store.refresh()
    await store.loadMore()
    assert.equal(store.inboxFolderRevision, 0)
    const base = { mailboxId: 1, active: true, snapshot: 'new', unchanged: false,
        serverTime: '2026-01-01', grantExpiresAt: '2099-01-01', requestId: 'request' }
    const started = Promise.withResolvers<void>()
    const release = Promise.withResolvers<void>()
    const connection = {
        ...base,
        async check() {
            started.resolve()
            await release.promise
            return { ...base, page: { ...page([4], null, 0), meta: { delta: true, next_cursor: null } } }
        },
        async page() { throw new Error('unexpected continuation') },
    }
    const checking = store.checkSocket(connection, 'auto')
    await started.promise
    assert.equal(store.folderChanged(7), true)
    assert.equal(store.folderChanged(7), false)
    assert.equal(store.inboxFolderRevision, 0, 'A notification cannot authorize actions on stale rows')
    connection.active = false
    release.resolve()
    assert.equal(await checking, false)
    assert.deepEqual(store.messages.map(row => row.id), [3, 2, 1])
    const connected = { ...connection, active: true, async check(snapshot: string | null) {
        assert.equal(snapshot, null)
        return { ...base, page: page([3, 1], null, 7) }
    } }
    assert.equal(await store.checkSocket(connected, 'auto'), true)
    assert.deepEqual(store.messages.map(row => row.id), [3, 1])
    assert.equal(store.inboxFolderRevision, 7)
    assert.equal(store.folderChanged(7), false)
    store.resetSession()
    assert.equal(store.inboxFolderRevision, undefined)
})

test('restoring the oldest of 33 letters reappears beyond the first page of a fully expanded inbox', async t => {
    const ids = Array.from({ length: 33 }, (_, i) => 33 - i)
    let epoch = 0
    t.mock.method(globalThis, 'fetch', (url: string) => {
        const snapshot = 'snapshot-' + epoch
        if (url === '/api/email') return Response.json({ data: box }, { headers: headers(snapshot) })
        const current = epoch === 1 ? ids.slice(0, -1) : ids
        const data = url.includes('?') ? page(current.slice(30), null, epoch) : page(current.slice(0, 30), 'more', epoch)
        return Response.json(data, { headers: headers(snapshot) })
    })
    const store = useEmailStore()
    await store.refresh()
    await store.loadMore()
    assert.deepEqual(store.messages.map(row => row.id), ids)
    epoch = 1
    store.folderChanged(epoch)
    await store.refresh()
    assert.deepEqual(store.messages.map(row => row.id), ids.slice(0, -1))
    epoch = 2
    store.folderChanged(epoch)
    await store.refresh()
    assert.deepEqual(store.messages.map(row => row.id), ids)
    assert.equal(store.nextCursor, null)
})

test('restoring the last visible letter in a partially expanded inbox leaves no gap at the cursor', async t => {
    const ids = [6, 5, 4, 3, 2, 1]
    let epoch = 0
    t.mock.method(globalThis, 'fetch', (url: string) => {
        const options = { headers: headers('snapshot-' + epoch) }
        if (url === '/api/email') return Response.json({ data: box }, options)
        const before = Number(new URL(url, 'http://mail.test').searchParams.get('cursor') ?? Infinity)
        const remaining = ids.filter(id => id < before && !(epoch === 1 && id === 3))
        const next = remaining.length > 2 ? String(remaining[1]) : null
        return Response.json(page(remaining.slice(0, 2), next, epoch), options)
    })
    const store = useEmailStore()
    await store.refresh()
    await store.loadMore()
    assert.deepEqual(store.messages.map(row => row.id), [6, 5, 4, 3])
    epoch = 1
    await store.rereadFolder()
    assert.ok(!store.messages.some(row => row.id === 3))
    epoch = 2
    store.folderChanged(epoch)
    await store.refresh()
    await store.loadMore()
    assert.deepEqual(store.messages.map(row => row.id), ids)
    assert.equal(store.nextCursor, null)
})

test('a stale socket continuation switches to one fresh HTTP read', async t => {
    let moved = false
    const reads: string[] = []
    t.mock.method(globalThis, 'fetch', (url: string) => {
        reads.push(url)
        const snapshot = moved ? 'new' : 'old'
        if (url === '/api/email') return Response.json({ data: box }, { headers: headers(snapshot) })
        const data = url.includes('?') ? page([1], null, 0) : moved ? page([2, 1], null, 7) : page([3, 2], 'more', 0)
        return Response.json(data, { headers: headers(snapshot) })
    })
    const store = useEmailStore()
    await store.refresh()
    await store.loadMore()
    reads.length = 0
    const socket = {
        mailboxId: 1, active: true,
        async check() {
            return { requestId: 'request', mailboxId: 1, snapshot: 'burst', serverTime: '2026-01-01', grantExpiresAt: '2099-01-01',
                unchanged: false, page: { data: [row(4)], meta: { delta: true, next_cursor: 'more' } }, continuation: 'ticket' }
        },
        async page() { moved = true; throw new SocketError('inbox_reset_required') },
    }
    assert.equal(await store.checkSocket(socket, 'manual'), true)
    assert.deepEqual(store.messages.map(row => row.id), [2, 1])
    assert.deepEqual(reads, ['/api/email', '/api/messages'])
})
