<script lang="ts">
const inboxPositions = new Map<number, { mailboxId: number, top: number }>()
</script>

<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch, watchEffect, watchPostEffect } from 'vue'
import { useRouter } from 'vue-router'
import { Check, ChevronDown, Inbox, Mail, MailOpen, Paperclip, RefreshCw } from '@lucide/vue'
import { locale } from '../locale'
import { pages } from '../i18n/pages'
import { inboxText as text } from '../i18n/inbox'
import { readerText } from '../i18n/reader'
import { useMailboxSync } from '../useMailboxSync'
import { useEmailStore } from '../stores/emailStore'
import { readerMatchesList, type InboxAnchor } from '../router/scroll'
import AddressCard from '../components/AddressCard.vue'
import MessageFolderAction from '../components/MessageFolderAction.vue'
import MessageReader from '../components/MessageReader.vue'
import MailboxWarning from '../components/MailboxWarning.vue'

const store = useEmailStore()
const permanent = computed(() => store.mailbox?.expires_at === null)
const router = useRouter()
const { now, online, guard, manualCheck, manualDisabled, refreshWarning, statusText, checkMail } = useMailboxSync(store)
const inboxTitle = ref<HTMLElement | null>(null)
const letterList = ref<HTMLUListElement | null>(null)
const selected = computed(() => store.messages.find(m => m.id === store.selectedId))

// Vue Router restores the document. Wide screens also scroll the inbox list itself.
function rememberListScroll() {
    if (!store.mailbox || !letterList.value || location.pathname !== '/') return
    const entry = history.state
    if (typeof entry?.position !== 'number') return
    if (!entry.inboxScrolled) history.replaceState({ ...entry, inboxScrolled: true }, '')
    inboxPositions.set(entry.position, { mailboxId: store.mailbox.id, top: letterList.value.scrollTop })
}

onMounted(() => {
    const entry = history.state
    const saved = entry?.inboxScrolled && inboxPositions.get(entry.position)
    if (!saved) return
    const stop = watchPostEffect(() => {
        if (store.loading) return
        if (letterList.value && store.mailbox?.id === saved.mailboxId) letterList.value.scrollTop = saved.top
        stop()
    })
})
const shortDate = computed(() => new Intl.DateTimeFormat(locale.value, { day: 'numeric', month: 'short' }))
const time = computed(() => new Intl.DateTimeFormat(locale.value, { hour: '2-digit', minute: '2-digit' }))
const today = computed(() => new Intl.DateTimeFormat(locale.value, { weekday: 'long', day: 'numeric', month: 'long' }))
const messageDate = (value: string) => {
    const received = new Date(value)
    return received.toDateString() === new Date(now.value).toDateString() ? time.value.format(received) : shortDate.value.format(received)
}
function readMessage(id: number) {
    const request = store.openMessage(id)
    void nextTick(() => {
        if (store.selectedId === id) document.getElementById('letter-subject')?.focus()
    })
    return request
}

function retryMessage() {
    const id = store.selectedId
    if (id !== null) return guard.run('retry:' + id, 1000, () => readMessage(id))
}

function openMessage(id: number) {
    return guard.run('open:' + id, 1000, () => {
        const entry = history.state
        if (router.currentRoute.value.fullPath === '/#reader') {
            // After the screen rotates, the wide list can select another letter in this reader entry.
            if (entry.messageId !== id) return router.replace({ path: '/', hash: '#reader', force: true, state: { messageId: id } })
            return
        }
        if (!window.matchMedia('(max-width: 600px)').matches) return readMessage(id)
        const row = document.getElementById('letter-' + id)
        const list = letterList.value
        if (!store.mailbox || !row || !list) return
        const index = store.messages.findIndex(message => message.id === id)
        const neighbors: number[] = []
        for (let distance = 1; index - distance >= 0 || index + distance < store.messages.length; distance++) {
            if (index - distance >= 0) neighbors.push(store.messages[index - distance].id)
            if (index + distance < store.messages.length) neighbors.push(store.messages[index + distance].id)
        }
        const mailboxId = store.mailbox.id
        const inboxAnchor: InboxAnchor = {
            mailboxId, messageId: id, neighbors, rowTop: row.getBoundingClientRect().top,
            documentTop: window.scrollY, listTop: list.scrollTop,
        }
        history.replaceState({ ...entry, inboxAnchor }, '')
        return router.push({ path: '/', hash: '#reader', state: { mailboxId, messageId: id, listPosition: entry.position } })
    })
}

let returningToList = false
function returnToList(usePair = true) {
    if (returningToList) return
    returningToList = true
    if (usePair && readerMatchesList(history.state)) {
        router.back()
        return
    }
    // An unavailable Forward entry may itself have a Forward destination.
    // Replacing it keeps the rest of the browser history reachable.
    void router.replace({ path: '/', state: { mailboxId: null, messageId: null, listPosition: null } }).then(failure => {
        if (!failure && router.currentRoute.value.fullPath === '/') inboxTitle.value?.focus()
    })
}

onMounted(() => {
    watch(router.currentRoute, (to, from, onCleanup) => {
        returningToList = false
        if (to.fullPath !== '/#reader') {
            if (from?.path === '/' && to.path !== '/') store.closeMessage()
            return
        }
        const entry = history.state
        if (!readerMatchesList(entry)) { returnToList(false); return }
        let opened = false
        const stop = watchEffect(() => {
            if (store.loading && !opened) return
            if (store.mailbox?.id !== entry.mailboxId
                || !store.messages.some(row => row.id === entry.messageId)
                || (opened && store.selectedId !== entry.messageId)) {
                returnToList(opened)
                return
            }
            if (!opened) {
                opened = true
                void readMessage(entry.messageId)
            }
        })
        onCleanup(() => { stop(); store.closeMessage() })
    }, { immediate: true })
})

async function back() {
    if (router.currentRoute.value.fullPath === '/#reader') { returnToList(); return }
    const id = store.selectedId
    if (!guard.run('back:' + id, 300, () => { store.closeMessage(); return true })) return
    await nextTick()
    const row = document.getElementById('letter-' + id) ?? inboxTitle.value
    row?.focus()
}

async function loadMore() {
    const from = router.currentRoute.value
    const lastId = store.messages.at(-1)?.id
    const action = guard.run('more:' + store.nextCursor, 1000, () => store.loadMore())
    if (!action) return
    await action
    const previous = store.messages.findIndex(message => message.id === lastId)
    const firstNew = previous >= 0 ? store.messages[previous + 1] : undefined
    if (!firstNew) return
    await nextTick()
    if (router.currentRoute.value === from) document.getElementById('letter-' + firstNew.id)?.focus()
}

</script>

<template>
    <div class="mail-page" :class="{ 'reading-letter': selected }">
        <header class="page-heading">
            <div>
                <h1>{{ permanent ? text.permanent : pages.home.heading }}</h1>
                <p v-if="!permanent">{{ pages.home.intro }}</p>
                <p class="today">{{ today.format(now) }}</p>
            </div>
        </header>
        <AddressCard :now="now" />
        <section class="mail-section" aria-labelledby="inbox-title">
            <div class="inbox-heading">
                <h2 id="inbox-title" ref="inboxTitle" tabindex="-1">{{ text.inbox }} <span v-if="store.checkedAt" class="count">{{ store.messages.length }}{{ store.nextCursor ? '+' : '' }}</span></h2>
                <RouterLink v-if="store.mailbox?.can_manage_trash" class="text-btn trash-link" to="/admin?folder=trash">{{ text.trash }}</RouterLink>
                <button class="btn neutral-btn check-mail" type="button" :class="{ checked: manualCheck === 'checked' }"
                    :disabled="manualDisabled" :aria-disabled="guard.blocked('check') || undefined"
                    :aria-busy="manualCheck === 'checking'" @click="checkMail">
                    <Check v-if="manualCheck === 'checked'" aria-hidden="true" />
                    <RefreshCw v-else :class="{ spinning: manualCheck === 'checking' }" aria-hidden="true" />
                    <span class="check-label">
                        <span :class="{ 'sizing-label': manualCheck !== 'idle' }">{{ text.check }}</span>
                        <span v-if="manualCheck !== 'idle'">{{ manualCheck === 'checking' ? text.checking : text.checked }}</span>
                    </span>
                </button>
            </div>
            <MailboxWarning :message="refreshWarning" />
            <div class="mail-surface">
                <div v-if="!store.messages.length" class="empty-state">
                    <div class="tray" aria-hidden="true"><span class="mail-tile mail-tile-back"></span><span class="mail-tile"><Mail /></span></div>
                    <h3 v-if="!store.checkedAt && (store.loading || store.rotating)">{{ text.loading }}</h3>
                    <h3 v-else-if="!store.checkedAt && (store.error || !online)">{{ text.unavailable }}</h3>
                    <h3 v-else>{{ text.empty }}</h3>
                    <p v-if="store.checkedAt">{{ text.sent }}<br>{{ text.appear }}</p>
                </div>
                <div v-else class="mail-panes">
                    <div class="list-pane">
                        <ul ref="letterList" class="letter-list" @scroll.passive="rememberListScroll">
                            <li v-for="message in store.messages" :key="message.id">
                                <button :id="'letter-' + message.id" class="letter-preview" type="button" :class="{ chosen: selected?.id === message.id }"
                                    :aria-disabled="guard.blocked('open:' + message.id) || undefined"
                                    :aria-current="selected?.id === message.id ? 'true' : undefined" @click="openMessage(message.id)">
                                    <span class="sender-initial" aria-hidden="true">{{ message.from?.trim().charAt(0).toLocaleUpperCase(locale) || '@' }}</span>
                                    <span class="sender">{{ message.from || readerText.unknownSender }}</span>
                                    <span class="letter-time">
                                        <template v-if="message.has_attachments">
                                            <Paperclip aria-hidden="true" />
                                            <span class="visually-hidden">{{ text.attachments }}</span>
                                        </template>
                                        <time :datetime="message.received_at">{{ messageDate(message.received_at) }}</time>
                                    </span>
                                    <span class="subject">{{ message.subject || readerText.noSubject }}</span>
                                </button>
                                <MessageFolderAction v-if="store.mailbox?.can_manage_trash && store.inboxFolderRevision !== undefined"
                                    compact :id="message.id" :subject="message.subject" folder="inbox"
                                    :revision="store.inboxFolderRevision" :refresh="store.rereadFolder" />
                            </li>
                        </ul>
                        <MailboxWarning :message="store.moreError" />
                        <button v-if="store.nextCursor" class="more-btn" type="button" :disabled="store.loadingMore || store.loading || store.checkingSocket" :aria-disabled="guard.blocked('more:' + store.nextCursor) || undefined" @click="loadMore">
                            <ChevronDown /> {{ store.loadingMore ? text.loadingMore : text.more }}
                        </button>
                    </div>
                    <MessageReader v-if="selected" :summary="selected" :message="store.detail" :error="store.detailError"
                        @back="back" @retry="retryMessage" />
                    <div v-else class="reader-placeholder"><MailOpen aria-hidden="true" /><p>{{ text.select }}</p></div>
                </div>
                <div class="mail-status">
                    <span><Inbox aria-hidden="true" />{{ statusText }}</span>
                    <span v-if="store.checkedAt"><span class="last-checked-label">{{ text.checked }} </span>{{ time.format(store.checkedAt) }}</span>
                </div>
                <span class="visually-hidden" role="status">{{ manualCheck === 'checked' ? text.checkedMail + ' ' : '' }}{{ store.checkedAt ? text.loaded + ': ' + store.messages.length : '' }}</span>
            </div>
        </section>
    </div>
</template>

<style scoped>
.inbox-heading:has(.trash-link) { flex-wrap: wrap; }
.trash-link { margin-inline-end: auto; min-height: 44px; }
.check-mail.btn:hover, .check-mail.btn:active { transform: none; }
.check-mail[aria-busy="true"] { cursor: progress; }
.check-mail.checked { color: var(--mm-primary); background: var(--mm-primary-soft); }
.check-label { display: grid; }
.check-label > span { grid-area: 1 / 1; }
.sizing-label { visibility: hidden; }
</style>
