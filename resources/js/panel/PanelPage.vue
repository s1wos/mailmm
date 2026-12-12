<script setup lang="ts">
import { computed, inject, nextTick, onBeforeUnmount, onMounted, provide, ref, shallowRef, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { finishScrollRestoration } from '../router/scroll'
import { useEmailStore } from '../stores/emailStore'
import { useActionGuard, useNavigationGuard } from '../useActionGuard'
import { notifyMailboxSessionChanged } from '../mailboxSocket'
import { realtimeKey, subscribeMailbox } from '../bootstrap'
import Archive from './Archive.vue'
import Dashboard from './Dashboard.vue'
import Errors from './Errors.vue'
import Login from './Login.vue'
import Mailboxes from './Mailboxes.vue'
import Message from './Message.vue'
import Settings from './Settings.vue'
import TemporaryMailboxes from './TemporaryMailboxes.vue'
import PanelIcon from './PanelIcon.vue'
import PanelNav from './PanelNav.vue'
import { panelDomainsKey, useDomainPreference } from './domainVisibility'
import { PanelHttpError, panelRequest, setPanelUser } from './http'
import { clearForwardDrafts } from './forwarding'
import { useArchiveSearch } from './useArchiveSearch'
import { adminSections, panelLoginTarget, panelTabs } from './routes'
import type { ErrorsPage, PanelPageData, PanelUser } from './types'

const route = useRoute()
const router = useRouter()
const mailbox = useEmailStore()
const path = computed(() => route.fullPath.split('#')[0])
const page = shallowRef<PanelPageData | null>(null)
const messageReadStartedAt = ref(0)
const { echo } = inject(realtimeKey, { echo: null, configurationFailed: ref(false) })
// The rendered page is temporarily empty when navigating between the archive and a letter.
const ownerMailbox = ref<number>()
const ownerArchive = ref<InstanceType<typeof Archive>>()
const savingPassword = computed(() => !!ownerArchive.value?.passwordState.pending)
watch(page, data => {
    if (data) ownerMailbox.value = (data.screen === 'archive' || data.screen === 'message') && data.can_manage_trash
        ? data.mailbox_id : undefined
}, { flush: 'sync' })
const user = shallowRef<PanelUser | null>(null)
const domainsVisible = useDomainPreference(user)
provide(panelDomainsKey, domainsVisible)
const tabCache = new Map<string, { data: PanelPageData, fetchedAt: number }>()
const tabFreshnessMs = 60_000
const restoredTab = ref(false)
const changingQuery = ref(false)
const backgroundRefresh = ref(false)
const correctionHeight = ref<number>()
const mailboxFormKey = ref(0)
let receiptTarget = ''
const tabRefreshFailed = ref(false)
let navigationTarget = ''
const actions = useActionGuard(() => !!user.value?.is_admin)
const navigation = useNavigationGuard(() => !!user.value?.is_admin, url => {
    navigationTarget = url.pathname + url.search
})
const error = ref('')
const errorRefreshFailed = ref(false)
const listRefresh = ref<'loading' | 'failed'>()
const signingOut = ref(false)
const main = ref<HTMLElement>()
const menu = ref<HTMLDetailsElement>()
const lifetime = new AbortController()
let currentRequest: AbortController | undefined
let validatingRequest: AbortController | undefined
let sessionCheck: AbortController | undefined
let checkAfterLoad = false
let expiryTimer: ReturnType<typeof setTimeout> | undefined
const displayedPath = ref('')
const archiveSearch = useArchiveSearch(router, () => {
    const recheck = !!currentRequest && (checkAfterLoad || validatingRequest === currentRequest)
    currentRequest?.abort()
    currentRequest = undefined
    changingQuery.value = false
    tabRefreshFailed.value = false
    if (listRefresh.value) displayedPath.value = ''
    listRefresh.value = undefined
    if (recheck) {
        checkAfterLoad = true
        void checkSession()
    }
}, () => {
    if ((!changingQuery.value && displayedPath.value !== path.value) || tabRefreshFailed.value || listRefresh.value === 'failed') {
        void load('retry', true)
    }
})
const adminArchive = computed(() => archiveSearch.onArchiveRoute && page.value?.screen === 'archive' && page.value.user.is_admin)
const archiveSearchStatus = computed(() => {
    const current = page.value
    if (!adminArchive.value || current?.screen !== 'archive') return
    if (archiveSearch.short || archiveSearch.dirty) return 'editing'
    const differentFilter = current.delivery !== archiveSearch.delivery || (current.recipient || '') !== archiveSearch.recipient
        || (!archiveSearch.recipient && (current.listQuery.search || '') !== archiveSearch.appliedSearch)
    if ((differentFilter && displayedPath.value !== path.value) || (archiveSearch.edited && changingQuery.value)) {
        return tabRefreshFailed.value ? 'failed' : 'loading'
    }
})

const active = computed(() => {
    const screen = page.value
    if (ownerMailbox.value && route.query.folder === 'trash') return '/admin?folder=trash'
    if (screen?.screen === 'message') return screen.backUrl.split('?')[0]
    if (screen?.screen === 'archive') return screen.user.is_admin ? '/admin/archive' : '/admin'
    if (screen?.screen === 'mailboxes') return '/admin/mailboxes'
    return route.path
})

function title(data: PanelPageData) {
    if (data.screen === 'message') return data.letter.subject || 'Без темы'
    if (data.screen === 'login') return 'Вход в панель'
    if (data.screen === 'archive' && !data.user.is_admin) return data.folder === 'trash' ? 'Корзина' : 'Моя почта'
    const section = adminSections[data.screen]
    return 'title' in section ? section.title : section.label
}

function sameAccount(a: PanelUser | null, b: PanelUser | null) {
    return a?.id === b?.id && a?.is_admin === b?.is_admin
}

function resetAccount() {
    archiveSearch.restore()
    checkAfterLoad = false
    clearTimeout(expiryTimer)
    tabCache.clear()
    restoredTab.value = false
    changingQuery.value = false
    receiptTarget = ''
    tabRefreshFailed.value = false
    listRefresh.value = undefined
    actions.reset()
    navigation.reset()
    navigationTarget = ''
    currentRequest?.abort()
    sessionCheck?.abort()
    ownerMailbox.value = undefined
    page.value = null
    user.value = null
    setPanelUser(null)
    mailbox.resetSession()
}

async function requireLogin() {
    const next = path.value
    if (user.value) clearForwardDrafts(user.value.id)
    resetAccount()
    if (route.path === '/admin/login') await load()
    else await router.replace({ path: '/admin/login', query: { next } })
}

async function authenticated(fallback: string) {
    const target = panelLoginTarget(router, route.query.next, fallback)
    resetAccount()
    await router.replace(target.page)
    if (target.download) {
        const link = document.createElement('a')
        link.href = target.download
        link.download = ''
        link.click()
    }
}

function closeMenuOnEscape() {
    if (!menu.value?.open) return
    menu.value.open = false
    menu.value.querySelector('summary')?.focus()
}

function closeMenuOnFocusOut(event: FocusEvent) {
    if (menu.value?.open && event.relatedTarget instanceof Node && !menu.value.contains(event.relatedTarget)) {
        menu.value.open = false
    }
}

async function contentReady(focus = true) {
    const target = route.fullPath
    await nextTick()
    if (target !== route.fullPath) return
    if (focus) {
        if (route.hash) {
            const targetHeading = document.getElementById(route.hash.slice(1))
            if (targetHeading?.id === 'auto-forwarding' || targetHeading?.id === 'q') targetHeading.focus({ preventScroll: true })
            targetHeading?.scrollIntoView()
        }
        else if (page.value?.screen === 'login') main.value?.querySelector<HTMLInputElement>('input')?.focus({ preventScroll: true })
        else main.value?.focus({ preventScroll: true })
    }
    finishScrollRestoration(target)
}

function showPage(data: PanelPageData) {
    const current = page.value
    // A delivery can start a read while the owner is saving a forwarding rule.
    if (data.screen === 'archive' && current?.screen === 'archive' && data.mailbox_id
        && data.mailbox_id === current.mailbox_id && sameAccount(data.user, current.user)
        && current.forwarding && data.forwarding && current.forwarding.version > data.forwarding.version) {
        data.forwarding = current.forwarding
    }
    page.value = data
}

function applyResponse(data: PanelPageData) {
    displayedPath.value = path.value
    correctionHeight.value = undefined
    if (data.user?.is_admin && panelTabs.includes(path.value) && !(data.screen === 'mailboxes' && data.credentials)) {
        tabCache.set(path.value, { data, fetchedAt: Date.now() })
    }
    showPage(data)
}

function invalidateOnSubmit(event: SubmitEvent) {
    if ((event.target as HTMLFormElement).method !== 'post') return
    currentRequest?.abort()
    if (listRefresh.value === 'loading') listRefresh.value = 'failed'
    tabCache.clear()
}

function syncClock(serverTime: string, refreshStartedAt?: number) {
    if (refreshStartedAt === undefined) {
        mailbox.setClock(serverTime)
        return
    }
    const now = mailbox.serverNow()
    const time = Date.parse(serverTime)
    if (time < refreshStartedAt) {
        const elapsed = Math.max(0, Math.ceil(now - refreshStartedAt))
        mailbox.setClock(new Date(time + elapsed).toISOString())
    } else if (time > now) mailbox.setClock(serverTime)
}

async function load(mode: 'reload' | 'navigate' | 'retry' = 'reload', sameSection = false) {
    clearTimeout(expiryTimer)
    listRefresh.value = undefined
    currentRequest?.abort()
    const cached = mode !== 'reload' && !checkAfterLoad ? tabCache.get(path.value) : undefined
    if (!sameSection || cached) correctionHeight.value = undefined
    const retainSearchField = adminArchive.value && archiveSearch.edited
    const previous = (sameSection || (mode === 'retry' && tabRefreshFailed.value)) && (!checkAfterLoad || retainSearchField) ? page.value : null
    const interactive = mode === 'retry' || navigationTarget === path.value
    navigationTarget = ''
    restoredTab.value = !!cached
    tabRefreshFailed.value = false
    backgroundRefresh.value = mode === 'reload' && !!previous && !changingQuery.value
    changingQuery.value = !!previous && !cached
    page.value = cached?.data ?? (previous?.screen === 'mailboxes' && previous.credentials
        ? { ...previous, credentials: null } : previous)
    error.value = ''
    document.title = (page.value ? title(page.value) : 'Панель') + ' · mailmm'
    if (menu.value && !backgroundRefresh.value) menu.value.open = false
    if (cached) {
        displayedPath.value = path.value
        checkExpiry()
        void contentReady(!sameSection || !!route.hash)
        // The journal polls on its own, and expiry can already have started a list refresh.
        if (cached.data.screen === 'errors' || listRefresh.value || (mode !== 'retry' && Date.now() - cached.fetchedAt < tabFreshnessMs)) return
    }
    if (changingQuery.value) checkExpiry()
    const refreshStartedAt = cached ? mailbox.serverNow() : undefined
    const readStartedAt = performance.now()
    const request = new AbortController()
    currentRequest = request
    try {
        const action = interactive ? 'navigate' : mode === 'reload' && sameSection ? 'background' : null
        const data = await panelRequest<PanelPageData | { redirect: string }>(path.value, {
            signal: request.signal,
            headers: action ? { 'X-Mailmm-Action': action } : {},
            retryLimitedRead: mode !== 'reload',
        })
        if (request.signal.aborted) return
        if ('redirect' in data) {
            await authenticated(data.redirect)
            return
        }
        if (data.screen === 'errors' && route.query.cursor && !data.entries.prev_page_url && data.entries.data.length) {
            tabCache.delete('/admin/errors')
            await router.replace('/admin/errors')
            return
        }
        if ('serverTime' in data) syncClock(data.serverTime, refreshStartedAt)
        while (checkAfterLoad) {
            checkAfterLoad = false
            validatingRequest = request
            const session = await panelRequest<{ user: PanelUser | null }>('/admin/session', { signal: request.signal })
            if (request.signal.aborted) return
            if (!sameAccount(session.user, data.user)) {
                await accountChanged(session.user)
                return
            }
        }
        if (user.value && !sameAccount(user.value, data.user)) {
            await accountChanged(data.user)
            return
        }
        if (user.value?.id !== data.user?.id) mailbox.resetSession()
        user.value = data.user
        setPanelUser(data.user?.id ?? null)
        if (goToLastPage(data)) return
        if (data.screen === 'message') messageReadStartedAt.value = readStartedAt
        applyResponse(data)
        changingQuery.value = false
        document.title = title(data) + ' · mailmm'
        checkExpiry()
        if (!cached) await contentReady(!previous || (!!route.hash && !backgroundRefresh.value))
    } catch (cause) {
        if (request.signal.aborted) return
        correctionHeight.value = undefined
        if ((cached || previous) && (!(cause instanceof PanelHttpError) || cause.status >= 500 || cause.status === 429
            || (retainSearchField && cause.status === 422))) {
            tabRefreshFailed.value = true
            if (checkAfterLoad) {
                checkAfterLoad = false
                void checkSession()
            }
            await contentReady(false)
            return
        }
        changingQuery.value = false
        if (cause instanceof PanelHttpError && cause.status === 401 && route.path !== '/admin/login') {
            await requireLogin()
            return
        }
        error.value = cause instanceof PanelHttpError ? cause.message : 'Не удалось загрузить страницу. Проверьте соединение.'
        if (cause instanceof PanelHttpError && (cause.status === 403 || cause.status === 404)) {
            tabCache.clear()
            ownerMailbox.value = undefined
            page.value = null
            checkAfterLoad = false
            void checkSession()
        }
        await contentReady()
    } finally {
        if (validatingRequest === request) validatingRequest = undefined
        if (currentRequest === request && !tabRefreshFailed.value) changingQuery.value = false
    }
}

function goToLastPage(data: PanelPageData) {
    const list = data.screen === 'archive' ? data.messages : data.screen === 'temporary-mailboxes' ? data.mailboxes : null
    if (!list || list.current_page <= list.last_page) return false
    const last = list.last_page
    // Remove obsolete rows immediately but keep their space until the replacement page arrives.
    correctionHeight.value = main.value?.offsetHeight
    showPage(data)
    tabCache.delete(route.path)
    const cursor = data.screen === 'archive' ? undefined : route.query.cursor
    void router.replace({ path: route.path, query: { ...route.query, page: last > 1 ? last : undefined, cursor }, hash: route.hash })
    return true
}

async function refreshList() {
    const screen = page.value?.screen
    if (adminArchive.value && archiveSearch.dirty) {
        // Mark the list stale so clearing the search draft refreshes the totals.
        displayedPath.value = ''
        return
    }
    if (changingQuery.value || (screen !== 'archive' && screen !== 'temporary-mailboxes') || listRefresh.value === 'loading') return
    listRefresh.value = 'loading'
    tabRefreshFailed.value = false
    currentRequest?.abort()
    const startedAt = mailbox.serverNow()
    const request = new AbortController()
    currentRequest = request
    try {
        const data = await panelRequest<PanelPageData>(path.value, {
            signal: request.signal, headers: { 'X-Mailmm-Action': 'background' },
        })
        if (request.signal.aborted) return
        if (data.screen !== screen || !sameAccount(data.user, user.value)) {
            await accountChanged(data.user)
            return
        }
        if (goToLastPage(data)) return
        syncClock(data.serverTime, startedAt)
        applyResponse(data)
        listRefresh.value = undefined
        checkExpiry()
    } catch (cause) {
        if (request.signal.aborted) return
        if (cause instanceof PanelHttpError && cause.status === 401) await requireLogin()
        else if (cause instanceof PanelHttpError && cause.status === 403) await accountChanged(user.value)
        else listRefresh.value = 'failed'
    }
}

function checkExpiry() {
    clearTimeout(expiryTimer)
    const current = page.value
    if (!current || !('serverTime' in current)) return
    const now = mailbox.serverNow()
    let nextExpiry = Infinity
    let expired = false
    function isCurrent(row: { expires_at: string | null }) {
        if (row.expires_at === null) return true
        const expiry = Date.parse(row.expires_at)
        if (expiry > now) {
            nextExpiry = Math.min(nextExpiry, expiry)
            return true
        }
        expired = true
        return false
    }
    if (current.screen === 'message') {
        if (!isCurrent(current.letter)) {
            ownerMailbox.value = undefined
            page.value = null
            error.value = 'Срок хранения письма истёк.'
            document.title = 'Письмо недоступно · mailmm'
            return
        }
    } else if (current.screen === 'dashboard') {
        const recentMessages = current.recentMessages.filter(isCurrent)
        if (expired) page.value = { ...current, recentMessages }
    } else if (current.screen === 'archive') {
        const data = current.messages.data.filter(isCurrent)
        if (expired) page.value = { ...current, messages: { ...current.messages, data } }
    } else {
        const data = current.mailboxes.data.filter(isCurrent)
        if (expired) page.value = { ...current, mailboxes: { ...current.mailboxes, data } }
    }
    if (current.screen === 'archive' || current.screen === 'temporary-mailboxes') {
        const listExpiry = current.nextExpiryAt ? Date.parse(current.nextExpiryAt) : Infinity
        if (expired || listExpiry <= now) {
            if (!listRefresh.value) void refreshList()
        } else nextExpiry = Math.min(nextExpiry, listExpiry)
    }
    if (Number.isFinite(nextExpiry)) {
        expiryTimer = setTimeout(checkExpiry, Math.min(nextExpiry - now, 2_147_483_647))
    }
}

async function accountChanged(account: PanelUser | null) {
    if (!account) return requireLogin()
    if (user.value) clearForwardDrafts(user.value.id)
    resetAccount()
    if (path.value === '/admin' || path.value === '/admin/') await load()
    else await router.replace('/admin')
}

async function checkSession() {
    checkExpiry()
    if (document.hidden || savingPassword.value) return
    if ((changingQuery.value && !tabRefreshFailed.value) || (!page.value && !error.value)) {
        tabCache.clear()
        checkAfterLoad = true
        return
    }
    sessionCheck?.abort()
    const request = new AbortController()
    sessionCheck = request
    try {
        const result = await panelRequest<{ user: PanelUser | null }>('/admin/session', { signal: request.signal })
        if (request.signal.aborted) return
        if (!currentRequest && page.value) checkAfterLoad = false
        if (sameAccount(result.user, user.value)) {
            if (ownerMailbox.value) void refreshFolder()
            else if (listRefresh.value === 'failed') void refreshList()
            return
        }
        await accountChanged(result.user)
    } catch (cause) {
        if (!request.signal.aborted && cause instanceof PanelHttpError && cause.status === 401) await requireLogin()
    }
}

let folderRead: Promise<boolean> | undefined
let readAgain = false
function refreshFolder(): Promise<boolean> {
    if (folderRead) {
        readAgain = true
        return folderRead
    }
    folderRead = (async () => {
        do {
            readAgain = false
            await load('reload', true)
        } while (readAgain && ownerMailbox.value && !lifetime.signal.aborted)
        return !tabRefreshFailed.value && !error.value && !changingQuery.value
    })().finally(() => { folderRead = undefined })
    return folderRead
}

function reloadRevokedMailbox() {
    ownerMailbox.value = undefined
    const current = page.value
    if (current?.screen !== 'archive' || current.folder !== 'inbox') return void load()

    // Hide private data immediately, keeping the password form mounted through session renewal.
    currentRequest?.abort()
    sessionCheck?.abort()
    clearTimeout(expiryTimer)
    const cleared = {
        ...current, can_manage_trash: false, forwarding: null, nextExpiryAt: null,
        messages: { ...current.messages, data: [], total: 0, prev_page_url: null, next_page_url: null },
    }
    page.value = cleared
    function reload() {
        if (page.value === cleared) void load('reload', true)
    }
    // A password change may revoke the old grant before the browser receives its new cookie.
    if (savingPassword.value) watch(savingPassword, reload, { once: true })
    else reload()
}

watch(ownerMailbox, (id, _, onCleanup) => {
    if (!echo || !id) return
    let seenReset = 0
    let seenInbox = 0
    let deliveryPending = false
    let tokenRetry: 'pending' | 'sent' | undefined
    function reconcile(reset = seenReset) {
        seenReset = Math.max(seenReset, reset)
        if (savingPassword.value) return
        const data = page.value
        if ((data?.screen !== 'message' && data?.screen !== 'archive') || data.mailbox_id !== id
            || displayedPath.value !== path.value || (changingQuery.value && !tabRefreshFailed.value) || document.hidden) return
        const missedDelivery = data.screen === 'archive' && data.folder === 'inbox'
            && (deliveryPending || (data.revision !== undefined && seenInbox > data.revision))
        deliveryPending = false
        if (missedDelivery || seenReset > (data.reset_revision ?? 0)) void refreshFolder()
    }
    // Compare the arriving page with notifications received while its request was in flight.
    const stop = watch([page, changingQuery], () => {
        if (tabRefreshFailed.value) return
        if (tokenRetry === 'pending' && !changingQuery.value && page.value && !error.value) {
            tokenRetry = 'sent'
            subscribe()
        }
        reconcile()
    })
    let retry: ReturnType<typeof setTimeout> | undefined
    let renewal: ReturnType<typeof setTimeout> | undefined
    let unsubscribe: (() => void) | undefined
    let probe: AbortController | undefined
    // Checks sent with the previous cookie can return a guest even after a successful PUT.
    const stopPassword = watch(savingPassword, saving => {
        if (saving) {
            sessionCheck?.abort()
            probe?.abort()
        } else if (ownerArchive.value) subscribe()
    })
    function cancelPending() {
        clearTimeout(renewal)
        clearTimeout(retry)
        probe?.abort()
    }
    async function checkRevision() {
        if (savingPassword.value) return
        clearTimeout(retry)
        probe?.abort()
        const request = new AbortController()
        probe = request
        try {
            const session = await panelRequest<{ user: PanelUser | null, mailbox_id?: number, reset_revision?: number, revision?: number }>(
                '/admin/session?folder=1', { signal: request.signal })
            if (request.signal.aborted) return
            if (!sameAccount(session.user, user.value)) await accountChanged(session.user)
            else if (session.mailbox_id !== id) await load()
            else {
                seenInbox = Math.max(seenInbox, session.revision ?? 0)
                reconcile(session.reset_revision)
            }
        } catch (cause) {
            if (request.signal.aborted) return
            if (cause instanceof PanelHttpError && cause.status === 401) await requireLogin()
            else retry = setTimeout(checkRevision, 5000)
        }
    }
    function subscribe() {
        cancelPending()
        unsubscribe?.()
        unsubscribe = subscribeMailbox(echo!, id!, {
            ready(_socket, grant) {
                tokenRetry = undefined
                clearTimeout(renewal)
                if (grant) {
                    const remaining = Date.parse(grant.grantExpiresAt) - Date.parse(grant.serverTime)
                    // The same socket reuses its grant until the server deadline has passed.
                    if (Number.isFinite(remaining)) {
                        renewal = setTimeout(subscribe, Math.min(Math.max(remaining + 1, 1), 2_147_483_647))
                    }
                }
                void checkRevision()
            },
            disconnected: cancelPending,
            delivery() {
                if (document.hidden || route.matched.at(-1)?.path !== '/admin' || route.query.folder === 'trash') return
                deliveryPending = true
                reconcile()
            },
            folderChanged: reconcile,
            revoked: reloadRevokedMailbox,
            denied(status) {
                if (savingPassword.value) return reloadRevokedMailbox()
                // Retry a stale token once, after the next successful read of this mailbox.
                if (status === 419 && !tokenRetry) tokenRetry = 'pending'
                if ([401, 403, 419].includes(status)) void refreshFolder()
                else retry = setTimeout(subscribe, 5000)
            },
        })
    }
    subscribe()
    onCleanup(() => { stop(); stopPassword(); cancelPending(); unsubscribe?.() })
}, { flush: 'sync' })

async function logout() {
    if (signingOut.value) return
    signingOut.value = true
    try {
        const result = await panelRequest<{ redirect: string }>('/admin/logout', { method: 'POST', signal: lifetime.signal })
        if (lifetime.signal.aborted) return
        if (user.value) clearForwardDrafts(user.value.id)
        notifyMailboxSessionChanged()
        resetAccount()
        await router.replace(result.redirect)
    } catch (cause) {
        if (!lifetime.signal.aborted && user.value) error.value = cause instanceof PanelHttpError ? cause.message : 'Не удалось выйти. Проверьте соединение.'
    } finally {
        signingOut.value = false
    }
}

function restoreDocument(event: PageTransitionEvent) {
    if (event.persisted) void load()
    else checkExpiry()
}

watch(() => page.value?.screen === 'errors' && !route.query.cursor && !changingQuery.value, (live, _, onCleanup) => {
    if (!live) return
    const request = new AbortController()
    let pending = false
    async function poll() {
        if (pending || document.hidden || signingOut.value) return
        pending = true
        try {
            const data = await panelRequest<ErrorsPage>('/admin/errors', { signal: request.signal })
            if (request.signal.aborted) return
            if (data.user.id !== user.value?.id || !data.user.is_admin) {
                await accountChanged(data.user)
                return
            }
            errorRefreshFailed.value = false
            applyResponse(data)
        } catch (cause) {
            if (request.signal.aborted) return
            if (cause instanceof PanelHttpError && cause.status === 401) await requireLogin()
            else if (cause instanceof PanelHttpError && cause.status === 403) {
                resetAccount()
                await router.replace('/admin')
            } else errorRefreshFailed.value = true
        } finally {
            pending = false
        }
    }
    const interval = 10_000
    const lastUpdate = tabCache.get('/admin/errors')?.fetchedAt
    if (lastUpdate !== undefined && Date.now() - lastUpdate >= interval) void poll()
    const timer = setInterval(poll, interval)
    onCleanup(() => {
        clearInterval(timer)
        request.abort()
        errorRefreshFailed.value = false
    })
}, { flush: 'sync' })

function openReceipt(url: string) {
    const target = router.resolve(url)
    const current = page.value
    const query = current?.screen === 'mailboxes' && current.mailboxes.current_page > 1
        ? { ...target.query, page: current.mailboxes.current_page } : target.query
    receiptTarget = router.resolve({ path: target.path, query }).fullPath
    void router.push(receiptTarget)
}

watch(path, (next, previous) => {
    if (!route.meta.panel) return
    if (adminArchive.value && archiveSearch.dirty) return
    if (next !== receiptTarget) mailboxFormKey.value++
    receiptTarget = ''
    void load('navigate', previous?.split('?')[0] === route.path || adminArchive.value)
}, { immediate: true })
watch(() => route.hash, hash => {
    if (page.value && (!changingQuery.value || backgroundRefresh.value)) void contentReady(!!hash)
})
onMounted(() => {
    window.addEventListener('focus', checkSession)
    window.addEventListener('online', checkSession)
    window.addEventListener('pagehide', resetAccount)
    window.addEventListener('pageshow', restoreDocument)
    document.addEventListener('visibilitychange', checkSession)
    window.addEventListener('panel-session-expired', requireLogin)
    window.addEventListener('panel-check-session', checkSession)
})
onBeforeUnmount(() => {
    lifetime.abort()
    resetAccount()
    window.removeEventListener('focus', checkSession)
    window.removeEventListener('online', checkSession)
    window.removeEventListener('pagehide', resetAccount)
    window.removeEventListener('pageshow', restoreDocument)
    document.removeEventListener('visibilitychange', checkSession)
    window.removeEventListener('panel-session-expired', requireLogin)
    window.removeEventListener('panel-check-session', checkSession)
})
</script>

<template>
    <a class="skip-link" href="#content">К содержимому</a>
    <div :class="{ workspace: user }" @click.capture="navigation.capture">
        <template v-if="user">
            <aside class="sidebar">
                <RouterLink class="wordmark" to="/admin" aria-label="mailmm, главная страница панели">mailmm</RouterLink>
                <PanelNav :user="user" :active="active" :can-manage-trash="!!ownerMailbox" :signing-out="signingOut || actions.blocked('logout')" @logout="actions.run('logout', 1000, logout)" />
            </aside>
            <div class="mobile-bar">
                <RouterLink class="wordmark" to="/admin">mailmm</RouterLink>
                <details ref="menu" class="mobile-menu" @keydown.esc="closeMenuOnEscape" @focusout="closeMenuOnFocusOut">
                    <summary><PanelIcon name="menu" />Меню</summary>
                    <div class="mobile-links"><PanelNav :user="user" :active="active" :can-manage-trash="!!ownerMailbox" :signing-out="signingOut || actions.blocked('logout')" @logout="actions.run('logout', 1000, logout)" /></div>
                </details>
            </div>
        </template>
        <main id="content" ref="main" :class="[user ? 'page' : 'login-wrap', { 'restored-tab': restoredTab }]" tabindex="-1"
            :style="correctionHeight ? { minHeight: correctionHeight + 'px' } : undefined"
            :inert="changingQuery && !archiveSearchStatus && !backgroundRefresh && !tabRefreshFailed" :aria-busy="(changingQuery && !tabRefreshFailed) || undefined" @submit.capture="invalidateOnSubmit">
            <div v-if="error" class="card form-card" role="alert">
                <p>{{ error }}</p>
                <button class="button secondary" :aria-disabled="actions.blocked(path) || undefined" @click="actions.run(path, 1000, () => load('retry'))">Повторить</button>
                <RouterLink class="text-action" to="/admin">В панель</RouterLink>
            </div>
            <Login v-else-if="page?.screen === 'login'" :page="page" @authenticated="authenticated" />
            <Dashboard v-else-if="page?.screen === 'dashboard'" :page="page" />
            <Errors v-else-if="page?.screen === 'errors'" :page="page" :refresh-failed="errorRefreshFailed" />
            <Archive v-else-if="page?.screen === 'archive'" ref="ownerArchive" :key="page.mailbox_id"
                :page="page" :refresh="listRefresh" :refresh-folder="refreshFolder"
                :delivery="archiveSearch.delivery" :short-search="archiveSearch.short"
                :search-value="archiveSearch.value" :search-recipient="archiveSearch.recipient" :search-status="archiveSearchStatus"
                @search-input="archiveSearch.edit" @search="archiveSearch.submit"
                @retry="refreshList" @rule-updated="showPage({ ...page, forwarding: $event })" />
            <Message v-else-if="page?.screen === 'message'" :page="page" :refresh-folder="refreshFolder" :read-started-at="messageReadStartedAt" />
            <Mailboxes v-else-if="page?.screen === 'mailboxes'" :key="mailboxFormKey" :page="page" :awaiting-page="changingQuery" @navigate="openReceipt"
                @credentials-issued="page = { ...page, credentials: $event }" />
            <TemporaryMailboxes v-else-if="page?.screen === 'temporary-mailboxes'" :page="page" :refresh="listRefresh"
                @refresh="changingQuery && tabRefreshFailed ? load('retry') : refreshList()" />
            <Settings v-else-if="page?.screen === 'settings'" :page="page" @domains-updated="page = { ...page, domains: $event }" />
            <p v-else role="status">Загрузка…</p>
            <p v-if="tabRefreshFailed && !archiveSearchStatus" class="notice" role="status">
                Не удалось обновить данные. Показана сохранённая версия.
                <button class="button secondary" @click="load('retry')">Повторить</button>
            </p>
        </main>
    </div>
</template>
