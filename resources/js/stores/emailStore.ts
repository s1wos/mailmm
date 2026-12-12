import { computed, ref, shallowRef } from 'vue'
import { defineStore } from 'pinia'
import type { AddressChoice, EmailMessage, Mailbox, MailboxDomainOption, MessagePage, MessageSummary } from '../model/types'
import { csrfHeaders } from '../csrf.ts'
import { MailboxError } from '../i18n/mailboxErrors.ts'
import { locale } from '../locale.ts'
import { notifyMailboxSessionChanged, type CheckReason, type InboxSocket, SocketError } from '../mailboxSocket.ts'

const requestTimeout = 15000
const domainOptionsCacheMs = 60 * 60 * 1000

function messageExpiry(message: MessageSummary) {
    return message.expires_at === null ? Infinity : Date.parse(message.expires_at)
}

class IssuancePaused extends MailboxError {
    constructor() { super('paused') }
}

class IssuanceQuotaExceeded extends MailboxError {
    constructor() { super('quota') }
}

class NoIssuableDomains extends MailboxError {
    options?: MailboxDomainOption[]
    constructor(options?: MailboxDomainOption[]) {
        super('noDomains')
        this.options = options
    }
}

class InvalidAddressChoice extends MailboxError {
    options?: MailboxDomainOption[]
    private readonly serverMessage?: string
    constructor(errors?: { domain?: string[], format?: string[] }, options?: MailboxDomainOption[]) {
        super(errors?.domain?.[0] ? 'domain' : errors?.format?.[0] ? 'format' : 'choice')
        this.serverMessage = errors?.domain?.[0] ?? errors?.format?.[0]
        this.options = options
    }

    get message() {
        return locale.value === 'ru' && this.serverMessage ? this.serverMessage : super.message
    }
}
class ServiceUnavailable extends MailboxError {}

class MessageMissing extends MailboxError {
    constructor() { super('missing') }
}

class RateLimited extends MailboxError {
    retryDelay: number | null
    code?: string
    constructor(retryAfter: string | null, code?: string) {
        super('rateLimit')
        this.code = code
        const delay = retryAfter && /^\d+$/.test(retryAfter)
            ? Number(retryAfter) * 1000 : Date.parse(retryAfter ?? '') - Date.now()
        this.retryDelay = Number.isFinite(delay) && delay <= 2_147_483_647 ? Math.max(0, delay) : null
    }
}
class InboxReset extends MailboxError {
    constructor() { super('reset') }
}

class MailboxChanged extends MailboxError {
    constructor() { super('changed') }
}

class CandidatesExhausted extends MailboxError {
    constructor() { super('exhausted') }
}

async function checkResponse(response: Response) {
    if (response.ok) return response

    const body = await response.json().catch(() => null)
    switch (response.status) {
        case 404:
            throw new MessageMissing()
        case 409:
            throw body?.code === 'inbox_reset_required' ? new InboxReset() : new MailboxChanged()
        case 419:
            throw new MailboxError('session')
        case 422:
            throw new InvalidAddressChoice(body?.errors, body?.options)
        case 429:
            if (body?.code === 'guest_issuance_quota_exceeded') throw new IssuanceQuotaExceeded()
            throw new RateLimited(response.headers.get('Retry-After'), body?.code)
        case 503:
            switch (body?.code) {
                case 'guest_issuance_paused': throw new IssuancePaused()
                case 'no_issuable_domains': throw new NoIssuableDomains(body.options)
                case 'mailbox_candidates_exhausted': throw new CandidatesExhausted()
            }
            break
    }

    throw response.status >= 500 ? new ServiceUnavailable('service') : new MailboxError('service')
}

// Keep the cause so a visible warning can change language without a new request.
function mailboxNotice() {
    const notice = shallowRef<MailboxError | string>('')
    return computed({
        get: () => typeof notice.value === 'string' ? notice.value : notice.value.message,
        set(cause: unknown) {
            if (typeof cause === 'string' || cause instanceof MailboxError) notice.value = cause
            else if (cause instanceof TypeError || cause instanceof DOMException) notice.value = new MailboxError('network')
            else notice.value = new MailboxError('service')
        },
    })
}

type ReceiptPosition = Pick<MessageSummary, 'id' | 'received_at'>

function compareReceived(a: ReceiptPosition, b: ReceiptPosition) {
    if (a.received_at === b.received_at) return b.id - a.id
    return a.received_at > b.received_at ? -1 : 1
}

export const useEmailStore = defineStore('email', () => {
    const mailbox = ref<Mailbox | null>(null)
    const panelUrl = ref<string | null>(null)
    const suspendedMailbox = ref<{ address: Mailbox, panelUrl: string | null } | null>(null)
    const socketMailboxId = computed(() => mailbox.value?.id ?? suspendedMailbox.value?.address.id)
    const reauthorizing = computed(() => suspendedMailbox.value !== null)
    const isAdmin = ref(globalThis.document?.querySelector?.<HTMLMetaElement>('meta[name="mailmm-is-admin"]')?.content === '1')
    const grantExpiresAt = ref<number | null>(null)
    const messages = ref<MessageSummary[]>([])
    const inboxFolderRevision = ref<number>()
    const nextCursor = ref<string | null>(null)
    const loadingMore = ref(false)
    const moreError = mailboxNotice()
    const earliestExpiry = computed(() => messages.value.reduce(
        (earliest, message) => Math.min(earliest, messageExpiry(message)), Infinity,
    ))
    const selectedId = ref<number | null>(null)
    const detail = ref<EmailMessage | null>(null)
    const detailError = mailboxNotice()
    const detailFailure = ref<'missing' | 'rate-limited' | 'temporary' | null>(null)
    const checkedAt = ref<number | null>(null)
    const loading = ref(false)
    const rotating = ref(false)
    const error = mailboxNotice()
    const rotationError = mailboxNotice()
    const issuancePaused = ref(false)
    const bootstrapFailure = ref<'recovering' | 'unavailable' | 'denied' | null>(null)
    const domainOptions = ref<MailboxDomainOption[]>([])
    const optionsLoading = ref(false)
    const optionsError = mailboxNotice()
    let optionsRequest = 0
    let optionsFreshUntil = 0
    let revision = 0
    let refreshRevision = 0
    let pendingRotation: { version: number, originalId: number } | null = null
    let pending: Promise<void> | null = null
    let pendingMore: Promise<void> | null = null
    let pendingSocket: Promise<boolean> | null = null
    let pendingOptions: Promise<void> | null = null
    const checkingSocket = ref(false)
    let refreshAgain = false
    let expanded = false
    let inboxSnapshot: string | null = null
    // A notification can advance this revision before the visible list is reread.
    let folderRevision = 0
    let expiryRecoveryBoundary: ReceiptPosition | null = null
    let detailRequest: AbortController | null = null
    let detailRetry: ReturnType<typeof setTimeout> | undefined
    let clock: { time: number, mark: number, wallTime: number } | null = null

    function anchoredNow() {
        return clock ? clock.time + (performance.now() - clock.mark) : -Infinity
    }

    function serverNow() {
        return clock ? Math.max(anchoredNow(), clock.time + (Date.now() - clock.wallTime)) : Date.now()
    }

    function setClock(value: string) {
        const time = Date.parse(value)
        if (Number.isFinite(time)) clock = { time, mark: performance.now(), wallTime: Date.now() }
    }

    function revoke(cause = new SocketError('access_revoked')) {
        resetSession()
        bootstrapFailure.value = 'denied'
        error.value = cause
    }

    function suspendAccess() {
        const previous = suspendedMailbox.value ?? (mailbox.value ? { address: mailbox.value, panelUrl: panelUrl.value } : null)
        resetSession()
        suspendedMailbox.value = previous
    }

    async function request(path: string, options: RequestInit = {}) {
        const version = revision
        const box = mailbox.value?.id
        const headers = new Headers(options.headers)
        headers.set('Accept', 'application/json')
        const method = options.method ?? 'GET'
        if (method !== 'GET') {
            for (const [name, token] of Object.entries(csrfHeaders())) headers.set(name, token)
        }
        const signal = options.signal ?? AbortSignal.timeout(requestTimeout)
        const response = await fetch(path, { method, headers, signal, body: options.body, credentials: 'same-origin', cache: 'no-store' })
        if (signal.aborted) throw signal.reason
        if (response.status === 401) {
            const revoked = new SocketError('access_revoked')
            // A rejected rotation advances the list revision while the current letter request remains valid.
            if (box === mailbox.value?.id && (version === revision || signal === detailRequest?.signal)) revoke(revoked)
            throw revoked
        }
        if (version === revision && (path === '/api/email' || path === '/api/emails')) {
            panelUrl.value = response.headers.get('X-Panel-Url')
            isAdmin.value = response.headers.get('X-Mailmm-Is-Admin') === '1'
        }
        return checkResponse(response)
    }

    function loadOptions() {
        if (pendingOptions) return pendingOptions
        if (Date.now() < optionsFreshUntil) return Promise.resolve()
        const read = readOptions().finally(() => { if (pendingOptions === read) pendingOptions = null })
        pendingOptions = read
        return read
    }

    function cacheOptions(options: MailboxDomainOption[]) {
        domainOptions.value = options
        optionsFreshUntil = Date.now() + domainOptionsCacheMs
    }

    async function readOptions() {
        const sequence = ++optionsRequest
        optionsLoading.value = optionsFreshUntil === 0
        optionsError.value = ''
        try {
            const response = await request('/api/email/options')
            const { data }: { data: MailboxDomainOption[] } = await response.json()
            if (sequence === optionsRequest) cacheOptions(data)
        } catch (cause) {
            if (sequence === optionsRequest) optionsError.value = cause
        } finally {
            if (sequence === optionsRequest) optionsLoading.value = false
        }
    }

    async function readPage(box: number, cursor?: string, more = false, range?: { since?: string, through?: string | null }) {
        const path = cursor ? '/api/messages?cursor=' + encodeURIComponent(cursor) : '/api/messages'
        const headers = new Headers()
        if (more) headers.set('X-Mailmm-Action', 'more')
        if (range?.since) headers.set('X-Inbox-Since', range.since)
        if (range?.through) headers.set('X-Inbox-Until', range.through)
        const response = await request(path, { headers })
        if (response.headers.get('X-Mailbox-Id') !== String(box)) return null
        return { page: await response.json() as MessagePage, snapshot: response.headers.get('X-Inbox-Snapshot') }
    }

    function closeMessage() {
        clearTimeout(detailRetry)
        detailRetry = undefined
        detailRequest?.abort()
        detailRequest = null
        selectedId.value = null
        detail.value = null
        detailError.value = ''
        detailFailure.value = null
    }

    async function openMessage(id: number) {
        const box = mailbox.value?.id
        if (!box || !messages.value.some(message => message.id === id)) return
        closeMessage()
        selectedId.value = id
        await readMessage(box, id, true)
    }

    async function readMessage(box: number, id: number, allowRetry: boolean) {
        const controller = new AbortController()
        const timer = setTimeout(() => controller.abort(), requestTimeout)
        detailRequest = controller
        detailFailure.value = null
        try {
            const response = await request('/api/messages/' + id, { signal: controller.signal })
            const payload: { data: EmailMessage } = await response.json()
            if (controller !== detailRequest) return
            if (response.headers.get('X-Mailbox-Id') !== String(box) || payload.data.id !== id || payload.data.folder === 'trash') {
                closeMessage()
                await refresh({ afterPending: true })
                return
            }
            detail.value = payload.data
        } catch (cause) {
            if (controller !== detailRequest) return
            if (cause instanceof MessageMissing) {
                messages.value = messages.value.filter(row => row.id !== id)
                closeMessage()
                detailFailure.value = 'missing'
                return
            }
            detailFailure.value = cause instanceof RateLimited ? 'rate-limited' : 'temporary'
            if (cause instanceof RateLimited && allowRetry && cause.retryDelay !== null) {
                detailRetry = setTimeout(() => {
                    detailRetry = undefined
                    if (mailbox.value?.id === box && selectedId.value === id) void readMessage(box, id, false)
                }, cause.retryDelay)
                return
            }
            detailError.value = cause
        } finally {
            clearTimeout(timer)
            if (controller === detailRequest) detailRequest = null
        }
    }

    function loadMore() {
        if (pendingMore) return pendingMore
        if (loading.value || rotating.value || checkingSocket.value) return Promise.resolve()
        if (folderRevision > 0 && !inboxSnapshot) return refresh()
        pendingMore = appendPage().finally(() => { pendingMore = null })
        return pendingMore
    }

    async function appendPage() {
        const version = revision
        const cursor = nextCursor.value
        const box = mailbox.value?.id
        if (!cursor || !box || loadingMore.value) return
        loadingMore.value = true
        moreError.value = ''
        try {
            const result = await readPage(box, cursor, true, { through: inboxSnapshot })
            if (version !== revision || mailbox.value?.id !== box || cursor !== nextCursor.value) return
            if (!result) {
                clear()
                void refresh({ afterPending: true })
                return
            }
            expanded = true
            const { page } = result
            messages.value.push(...page.data)
            nextCursor.value = page.meta.next_cursor
            const tail = page.data.at(-1)
            if (expiryRecoveryBoundary && tail) {
                expiryRecoveryBoundary = { id: tail.id, received_at: tail.received_at }
            }
        } catch (cause) {
            if (version !== revision || mailbox.value?.id !== box) return
            if (cause instanceof InboxReset) {
                inboxSnapshot = null
                void refresh({ afterPending: true })
            } else moreError.value = cause
        } finally {
            if (mailbox.value?.id === box) loadingMore.value = false
        }
    }

    function clear() {
        mailbox.value = null
        suspendedMailbox.value = null
        messages.value = []
        rotationError.value = ''
        closeMessage()
        expanded = false
        inboxSnapshot = null
        folderRevision = 0
        inboxFolderRevision.value = undefined
        expiryRecoveryBoundary = null
        nextCursor.value = null
        loadingMore.value = false
        moreError.value = ''
        checkedAt.value = null
        grantExpiresAt.value = null
    }

    function resetSession() {
        revision++
        optionsRequest++
        pendingOptions = null
        pendingRotation = null
        rotating.value = false
        clear()
        panelUrl.value = null
        isAdmin.value = false
        issuancePaused.value = false
        bootstrapFailure.value = null
        error.value = ''
        domainOptions.value = []
        optionsFreshUntil = 0
        optionsError.value = ''
        optionsLoading.value = false
        refreshAgain = false
    }

    function folderChanged(epoch: number) {
        if (epoch <= folderRevision) return false
        folderRevision = epoch
        revision++
        inboxSnapshot = null
        return true
    }

    async function rereadFolder() {
        revision++
        inboxSnapshot = null
        await refresh({ afterPending: true })
        return !error.value && inboxSnapshot !== null
    }

    function confirmFolder(epoch?: number) {
        inboxFolderRevision.value = epoch
        if (epoch === undefined) return
        folderRevision = Math.max(folderRevision, epoch)
        if (detail.value?.can_manage_trash) detail.value.reset_revision = epoch
    }

    function expire(now: number) {
        if (earliestExpiry.value <= now) {
            const boundary = messages.value.at(-1)
            const anchoredTime = anchoredNow()
            let uncertain = false
            messages.value = messages.value.filter(message => {
                const expires = messageExpiry(message)
                if (expires > now) return true
                if (expires > anchoredTime) uncertain = true
                return false
            })
            // Wall time can jump ahead. Recheck the list if wall time alone dropped a header.
            if (uncertain || !expanded) {
                if (uncertain && expanded && boundary && !expiryRecoveryBoundary) {
                    expiryRecoveryBoundary = { id: boundary.id, received_at: boundary.received_at }
                }
                inboxSnapshot = null
            } else if (inboxSnapshot && boundary && messageExpiry(boundary) <= now) {
                nextCursor.value = null
            }
            if (!messages.value.some(message => message.id === selectedId.value)) closeMessage()
        }
        if (!mailbox.value?.expires_at || Date.parse(mailbox.value.expires_at) > now) return false
        resetSession()
        return true
    }

    async function readDeltas(
        first: MessagePage, nextPage: (cursor: string) => Promise<MessagePage | null>, current: () => boolean,
    ) {
        const rows: MessageSummary[] = []
        let page: MessagePage | null = first
        while (page?.meta.delta && current()) {
            rows.push(...page.data)
            const next = page.meta.next_cursor
            if (!next) return rows
            page = await nextPage(next)
        }
        return null
    }

    function applyDelta(rows: MessageSummary[], snapshot: string, now: number) {
        const boundary = nextCursor.value ? messages.value.at(-1) : undefined
        const merged = new Map(messages.value.map(row => [row.id, row]))
        for (const row of rows) {
            if (!boundary || compareReceived(row, boundary) <= 0) merged.set(row.id, row)
        }
        messages.value = [...merged.values()].filter(row => messageExpiry(row) > now).sort(compareReceived)
        if (boundary && messageExpiry(boundary) <= now) nextCursor.value = null
        inboxSnapshot = snapshot
        if (!messages.value.some(row => row.id === selectedId.value)) closeMessage()
    }

    async function applyPages(
        snapshot: string | null, first: MessagePage | null,
        nextPage: (cursor: string) => Promise<MessagePage | null>, current: () => boolean,
    ) {
        const boundaryCursor = nextCursor.value
        const fullyExpanded = expanded && !boundaryCursor
        const rows: MessageSummary[] = []
        let page = first
        let next: string | null = null
        while (page && current()) {
            const oldest = expanded ? expiryRecoveryBoundary ?? messages.value.at(-1) : messages.value.find(row => row.id === selectedId.value)
            next = page.meta.next_cursor
            const boundaryIndex = oldest && !fullyExpanded ? page.data.findIndex(row => compareReceived(row, oldest) >= 0) : -1
            // If the boundary letter moved to trash, keep the full page and its matching cursor.
            if (expanded && boundaryIndex >= 0 && page.data[boundaryIndex].id === oldest?.id) {
                rows.push(...page.data.slice(0, boundaryIndex + 1))
                if (boundaryIndex + 1 < page.data.length) next = boundaryCursor
            } else {
                rows.push(...page.data)
            }
            if ((!oldest && !fullyExpanded) || boundaryIndex >= 0 || !next) break
            page = await nextPage(next)
        }
        if (!current() || !page) return false
        messages.value = rows
        nextCursor.value = next
        inboxSnapshot = snapshot
        expiryRecoveryBoundary = null
        if (!messages.value.some(message => message.id === selectedId.value)) closeMessage()
        return true
    }

    async function load(version: number, rotation?: { from: number, choice: AddressChoice }) {
        for (let attempt = 0; attempt < 2; attempt++) {
            const response = attempt === 0 && rotation
                ? await request('/api/emails', {
                    method: 'POST',
                    headers: { 'X-Expected-Mailbox-Id': String(rotation.from), 'Content-Type': 'application/json' },
                    body: JSON.stringify(rotation.choice),
                })
                : await request('/api/email')
            if (version !== revision) return
            const { data }: { data: Mailbox } = await response.json()
            if (version !== revision) return
            setClock(response.headers.get('X-Server-Time') ?? response.headers.get('Date') ?? '')
            if (mailbox.value?.id !== data.id) clear()
            mailbox.value = data
            bootstrapFailure.value = null
            const expires = Date.parse(response.headers.get('X-Mailbox-Grant-Expires-At') ?? '')
            // HTTP supplies an initial deadline but does not renew an existing socket grant.
            if (Number.isFinite(expires)) grantExpiresAt.value ??= expires
            issuancePaused.value = false
            const snapshot = response.headers.get('X-Inbox-Snapshot')
            if (snapshot !== null && snapshot === inboxSnapshot) {
                checkedAt.value = Date.now()
                error.value = ''
                return
            }

            const since = expanded ? inboxSnapshot : null
            const first = await readPage(data.id, undefined, false, since ? { since } : undefined)
            if (version !== revision) return
            let applied: boolean
            if (first?.page.meta.delta && since && first.snapshot) {
                const through = first.snapshot
                const rows = await readDeltas(first.page, async cursor => {
                    const result = await readPage(data.id, cursor, false, { since, through })
                    return result?.snapshot === through ? result.page : null
                }, () => version === revision && inboxSnapshot === since)
                if (version !== revision) return
                if (inboxSnapshot !== since) continue
                if (rows) applyDelta(rows, through, anchoredNow())
                applied = rows !== null
            } else {
                const through = first?.snapshot ?? snapshot
                applied = await applyPages(through, first?.page ?? null,
                    async cursor => (await readPage(data.id, cursor, false, { through }))?.page ?? null, () => version === revision)
                if (version !== revision) return
            }
            if (!applied) {
                clear()
                continue
            }
            confirmFolder(first?.page.meta.reset_revision)
            checkedAt.value = Date.now()
            error.value = ''
            return
        }
        throw new MailboxError('reload')
    }

    function checkSocket(socket: InboxSocket, reason: CheckReason, deliveryId?: number, folder?: number): Promise<boolean> {
        if (!socket.active || rotating.value || socketMailboxId.value !== socket.mailboxId) return Promise.resolve(false)
        if (pendingSocket) {
            return pendingSocket.catch(() => false).then(() => checkSocket(socket, reason, deliveryId, folder))
        }
        const version = revision
        const current = () => version === revision && socket.active && socketMailboxId.value === socket.mailboxId
        const previous = [pending, pendingMore]
        checkingSocket.value = true
        pendingSocket = (async () => {
            await Promise.all(previous)
            if (!current()) return false
            try {
                const since = inboxSnapshot
                const delta = expanded && since !== null
                let reply = await socket.check(since, reason, deliveryId, delta, folder)
                if (!current()) return false
                const snapshot = reply.snapshot
                if (reply.mailboxId !== socket.mailboxId) throw new SocketError('invalid_request')
                if (reply.unchanged) {
                    if (since !== snapshot) throw new SocketError('invalid_request')
                    if (inboxSnapshot !== since) return false
                } else {
                    if (!reply.page) throw new SocketError('invalid_request')
                    const first = reply.page
                    const nextPage = async () => {
                        if (!reply.continuation) throw new SocketError('invalid_request')
                        reply = await socket.page(reply.continuation)
                        if (reply.mailboxId !== socket.mailboxId || reply.snapshot !== snapshot || !reply.page
                            || reply.page.meta.delta !== first.meta.delta) {
                            throw new SocketError('invalid_request')
                        }
                        return reply.page
                    }
                    if (first.meta.delta) {
                        if (!delta) throw new SocketError('invalid_request')
                        const rows = await readDeltas(first, nextPage, () => current() && inboxSnapshot === since)
                        if (!rows || !current() || inboxSnapshot !== since) return false
                        applyDelta(rows, snapshot, Date.parse(reply.serverTime))
                    } else if (!await applyPages(snapshot, first, nextPage, current) || !current()) {
                        return false
                    }
                    confirmFolder(first.meta.reset_revision)
                }
                if (suspendedMailbox.value) {
                    mailbox.value = suspendedMailbox.value.address
                    panelUrl.value = suspendedMailbox.value.panelUrl
                    suspendedMailbox.value = null
                }
                setClock(reply.serverTime)
                const expires = Date.parse(reply.grantExpiresAt)
                if (Number.isFinite(expires)) grantExpiresAt.value = expires
                checkedAt.value = Date.now()
                error.value = ''
                return true
            } catch (cause) {
                if (!current()) return false
                if (cause instanceof SocketError && cause.code === 'inbox_reset_required') {
                    inboxSnapshot = null
                    await load(version)
                    return current() && inboxSnapshot !== null
                }
                if (cause instanceof SocketError && cause.code === 'access_revoked') {
                    // A check can reach the server after expiry but before the next renewal tick.
                    if (mailbox.value?.expires_at === null && grantExpiresAt.value !== null && grantExpiresAt.value <= serverNow()) {
                        suspendAccess()
                    } else revoke(cause)
                } else error.value = cause
                throw cause
            }
        })().finally(() => {
            pendingSocket = null
            checkingSocket.value = false
        })
        return pendingSocket
    }

    function finishRotation(version: number) {
        if (pendingRotation?.version !== version) return
        rotating.value = false
        if (version === revision && !mailbox.value && bootstrapFailure.value === 'recovering') return
        if (version === revision && mailbox.value && mailbox.value.id !== pendingRotation.originalId) notifyMailboxSessionChanged()
        pendingRotation = null
    }

    async function loadCurrent(version: number) {
        try {
            try {
                await load(version)
            } catch (cause) {
                if (!(cause instanceof InboxReset) || version !== revision) throw cause
                inboxSnapshot = null
                await load(version)
            }
        } catch (cause) {
            if (version !== revision) return
            const transient = cause instanceof TypeError || cause instanceof DOMException || cause instanceof ServiceUnavailable
            bootstrapFailure.value = transient ? 'recovering' : 'unavailable'
            issuancePaused.value = cause instanceof IssuancePaused
            if (issuancePaused.value || cause instanceof IssuanceQuotaExceeded || cause instanceof NoIssuableDomains
                || cause instanceof CandidatesExhausted) clear()
            error.value = cause
        }
        if (!rotating.value) finishRotation(version)
    }

    function refresh({ afterPending = false } = {}): Promise<void> {
        if (rotating.value) return Promise.resolve()
        if (pending) {
            if (afterPending || refreshRevision !== revision) refreshAgain = true
            return pending
        }
        loading.value = true
        pending = (async () => {
            if (pendingSocket) await pendingSocket.catch(() => {})
            if (pendingMore) await pendingMore
            do {
                refreshAgain = false
                refreshRevision = revision
                await loadCurrent(refreshRevision)
            } while (refreshAgain && !rotating.value)
        })().finally(() => {
            pending = null
            loading.value = false
        })
        return pending
    }

    async function rotate(choice: AddressChoice = {}) {
        if (rotating.value || !mailbox.value?.expires_at) return
        const originalId = mailbox.value.id
        rotating.value = true
        const version = ++revision
        pendingRotation = { version, originalId }
        rotationError.value = ''
        error.value = ''
        try {
            await Promise.all([pending, pendingMore])
            if (version !== revision) return
            await load(version, { from: originalId, choice })
        } catch (cause) {
            if (version !== revision) return
            if (mailbox.value?.id === originalId) {
                if (cause instanceof InvalidAddressChoice || cause instanceof NoIssuableDomains) {
                    optionsRequest++
                    pendingOptions = null
                    if (Array.isArray(cause.options)) {
                        cacheOptions(cause.options)
                        optionsError.value = ''
                        optionsLoading.value = false
                    } else {
                        domainOptions.value = []
                        optionsFreshUntil = 0
                        await loadOptions()
                    }
                    return cause.message
                }
                if (cause instanceof CandidatesExhausted) return cause.message
                if (cause instanceof IssuancePaused || cause instanceof IssuanceQuotaExceeded
                    || (cause instanceof RateLimited && cause.code === 'action_rate_limited')) {
                    rotationError.value = cause
                    return
                }
            }
            clear()
            await loadCurrent(version)
            if (version === revision && mailbox.value && (mailbox.value.id === originalId || cause instanceof MailboxChanged)) {
                rotationError.value = cause
            }
        } finally {
            finishRotation(version)
        }
    }

    return {
        mailbox, panelUrl, isAdmin, grantExpiresAt, checkSocket, checkingSocket, revoke, suspendAccess, reauthorizing, socketMailboxId,
        messages, inboxFolderRevision, nextCursor, loadingMore, moreError, selectedId, detail, detailError, detailFailure,
        checkedAt, loading, rotating, error, rotationError, issuancePaused, bootstrapFailure, serverNow, setClock, refresh, rotate, expire, loadMore, openMessage, closeMessage,
        domainOptions, optionsLoading, optionsError, loadOptions, resetSession, folderChanged, rereadFolder,
    }
})
