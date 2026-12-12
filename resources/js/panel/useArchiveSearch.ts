import { computed, onScopeDispose, reactive, ref, watch } from 'vue'
import type { Router } from 'vue-router'
import type { ArchivePage } from './types'

// Match the whitespace and invisible characters stripped by Laravel Str::trim.
const padding = String.raw`[\p{White_Space}\0\u00ad\u034f\u061c\u115f\u1160\u17b4\u17b5\u180e\u200b-\u200f\u2060-\u2065\u206a-\u206f\u2800\u3164\ufeff\uffa0\u{1d159}\u{1d173}-\u{1d17a}\u{e0020}]`
const edgePadding = new RegExp('^' + padding + '+|' + padding + '+$', 'gu')

function searchTerm(text: unknown) {
    return typeof text === 'string' ? text.replace(edgePadding, '') : ''
}

export function useArchiveSearch(router: Router, cancelRead: () => void, retryCurrent: () => void) {
    const route = router.currentRoute
    const value = ref('')
    const edited = ref(false)
    const recipient = computed(() => searchTerm(route.value.query.recipient))
    const appliedSearch = computed(() => searchTerm(route.value.query.search))
    const explicitDelivery = computed(() => {
        const filter = searchTerm(route.value.query.delivery)
        return filter === 'mailbox' || filter === 'unassigned' || filter === 'all' ? filter : undefined
    })
    const delivery = computed(() => explicitDelivery.value ?? (recipient.value || appliedSearch.value ? 'all' : 'mailbox'))
    const onArchiveRoute = computed(() => {
        const path = route.value.matched.at(-1)?.path
        return path === '/admin/archive' || (path === '/admin' && 'recipient' in route.value.query)
    })
    const term = computed(() => searchTerm(value.value))
    const short = computed(() => (edited.value || !recipient.value) && !!term.value && [...term.value].length < 2)
    const dirty = computed(() => term.value !== (recipient.value || appliedSearch.value) || (edited.value && !!recipient.value))
    let timer: ReturnType<typeof setTimeout> | undefined
    let navigationTarget = ''

    function cancelTimer() {
        clearTimeout(timer)
        timer = undefined
    }

    function restore() {
        cancelTimer()
        value.value = recipient.value || appliedSearch.value
        edited.value = false
    }

    watch(route, to => {
        if (to.fullPath !== navigationTarget) restore()
        navigationTarget = ''
    }, { immediate: true, flush: 'sync' })

    const removeGuard = router.beforeEach(to => {
        if (to.fullPath !== navigationTarget) cancelTimer()
    })
    // A popstate can wait on other navigation guards before the current route changes.
    const stopHistory = router.options.history.listen(cancelTimer)
    onScopeDispose(() => {
        cancelTimer()
        removeGuard()
        stopHistory()
    })

    function submit(selection?: ArchivePage['delivery']) {
        cancelTimer()
        if (!onArchiveRoute.value || short.value) return
        const clearingPage = !term.value && edited.value && (route.value.query.page || route.value.query.cursor)
        const switching = selection !== undefined && selection !== delivery.value
        if (!switching && !dirty.value && !clearingPage && !navigationTarget) {
            retryCurrent()
            return
        }
        const filter = recipient.value && !edited.value ? { recipient: recipient.value } : { search: term.value || undefined }
        // Bare search URLs historically cover all mail. Pin a search started from the default mailbox view.
        const selected = selection ?? explicitDelivery.value ?? (term.value && delivery.value === 'mailbox' ? 'mailbox' : undefined)
        const target = router.resolve({ path: '/admin/archive', query: { ...filter, delivery: selected } })
        if (navigationTarget === target.fullPath) return
        navigationTarget = target.fullPath
        void router.replace(target.fullPath).finally(() => {
            if (navigationTarget === target.fullPath) navigationTarget = ''
        })
    }

    function edit(text: string) {
        const previous = term.value
        value.value = text
        if (term.value === previous && timer === undefined) return
        cancelTimer()
        if (term.value !== previous) {
            edited.value = true
            cancelRead()
            if (navigationTarget) {
                navigationTarget = ''
                void router.replace(route.value.fullPath)
            }
        }
        if (!term.value) submit()
        else if (!short.value) timer = setTimeout(submit, 400)
    }

    return reactive({ value, recipient, appliedSearch, delivery, short, dirty, edited, onArchiveRoute, edit, submit, restore })
}
