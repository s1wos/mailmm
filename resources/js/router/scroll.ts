import type { HistoryState, RouterScrollBehavior } from 'vue-router'

export type InboxAnchor = {
    mailboxId: number, messageId: number, neighbors: number[],
    rowTop: number, documentTop: number, listTop: number,
}

function isId(value: unknown): value is number {
    return typeof value === 'number' && Number.isSafeInteger(value) && value > 0
}

export function readInboxAnchor(entry: HistoryState | null): InboxAnchor | null {
    const anchor = entry?.inboxAnchor
    if (!anchor || typeof anchor !== 'object' || Array.isArray(anchor)) return null
    const { mailboxId, messageId, neighbors, rowTop, documentTop, listTop } = anchor
    if (!isId(mailboxId) || !isId(messageId) || !Array.isArray(neighbors) || !neighbors.every(isId)
        || typeof rowTop !== 'number' || !Number.isFinite(rowTop)
        || typeof documentTop !== 'number' || !Number.isFinite(documentTop)
        || typeof listTop !== 'number' || !Number.isFinite(listTop)) return null
    return { mailboxId, messageId, neighbors, rowTop, documentTop, listTop }
}

export function readerMatchesList(entry: HistoryState | null): boolean {
    return !!entry && entry.current === '/#reader' && typeof entry.back === 'string'
        && entry.back.split(/[?#]/, 1)[0] === '/' && entry.back !== '/#reader'
        && isId(entry.position) && entry.listPosition === entry.position - 1
        && isId(entry.mailboxId) && isId(entry.messageId)
}

export function resolveInboxRow(anchor: InboxAnchor, mailboxId: number | undefined, visibleIds: number[]) {
    if (anchor.mailboxId !== mailboxId) return null
    const visible = new Set(visibleIds)
    if (visible.has(anchor.messageId)) return anchor.messageId
    return anchor.neighbors.find(id => visible.has(id)) ?? null
}

type RenderedPage = { path: string, mailboxId?: number, messages: readonly { id: number }[] }
let rendered: RenderedPage | undefined
let pending: { path: string, position: ScrollToOptions } | { path: string, anchor: InboxAnchor } | undefined

function restoreRow(anchor: InboxAnchor, page: RenderedPage) {
    const id = resolveInboxRow(anchor, page.mailboxId, page.messages.map(row => row.id))
    const row = id === null ? null : document.getElementById('letter-' + id)
    if (!row) {
        document.getElementById('inbox-title')?.focus()
        return
    }
    window.scrollTo({ top: anchor.documentTop })
    const list = row.closest<HTMLElement>('.letter-list')
    if (list && list.scrollHeight > list.clientHeight) {
        list.scrollTop = anchor.listTop
        // After the screen rotates, the target may lie outside the scrollable pane. Keep the row
        // inside the pane first, then move the document by the remaining distance.
        const bounds = list.getBoundingClientRect()
        const rect = row.getBoundingClientRect()
        const topInPane = Math.max(bounds.top, Math.min(anchor.rowTop, bounds.bottom - rect.height))
        list.scrollTop += rect.top - topInPane
    }
    window.scrollBy({ top: row.getBoundingClientRect().top - anchor.rowTop })
    row.focus({ preventScroll: true })
}

export function resetScrollRestoration() {
    rendered = undefined
    pending = undefined
}

// A history entry can point past the bottom of the loading screen.
export function finishScrollRestoration(path: string, mailboxId?: number, messages: readonly { id: number }[] = []) {
    rendered = { path, mailboxId, messages }
    if (pending?.path === path) {
        if ('anchor' in pending) restoreRow(pending.anchor, rendered)
        else window.scrollTo(pending.position)
        pending = undefined
    }
}

export const scrollBehavior: RouterScrollBehavior = (to, from, saved) => {
    if (to.path === '/' && to.hash !== '#reader' && from.fullPath === '/#reader' && history.state?.forward === from.fullPath) {
        const anchor = readInboxAnchor(history.state)
        if (anchor) {
            if (rendered?.path === to.fullPath) restoreRow(anchor, rendered)
            else pending = { path: to.fullPath, anchor }
            return false
        }
    }
    if (saved) {
        if (rendered?.path === to.fullPath) return saved
        pending = { path: to.fullPath, position: saved }
        return false
    }
    return to.hash || to.path === from.path ? false : { top: 0 }
}
