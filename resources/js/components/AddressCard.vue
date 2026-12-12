<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { AtSign, Check, ChevronDown, Clock3, Copy, Forward, Infinity as InfinityIcon, Repeat2, Search, X } from '@lucide/vue'
import { RouterLink, useRouter } from 'vue-router'
import { addressText as labels } from '../i18n/address'
import { locale } from '../locale'
import { useEmailStore } from '../stores/emailStore'
import { useActionGuard } from '../useActionGuard'
import { useCopyText } from '../useCopyText'
import type { AddressFormat } from '../model/types'
import AddressPlane from './AddressPlane.vue'
import MailboxWarning from './MailboxWarning.vue'

const props = defineProps<{ now: number }>()
const store = useEmailStore()
const router = useRouter()
const guard = useActionGuard(() => store.isAdmin)
const dialog = ref<HTMLDialogElement | null>(null)
const pressedBackdrop = ref(false)
const domainSelect = ref<HTMLSelectElement | null>(null)
const domainsDisabled = computed(() => store.optionsLoading || store.rotating || !store.domainOptions.length)
const cancelButton = ref<HTMLButtonElement | null>(null)
const preferredDomain = ref('')
const domain = computed({
    get: () => store.domainOptions.some(option => option.domain === preferredDomain.value) ? preferredDomain.value : '',
    set: (value: string) => { preferredDomain.value = value },
})
const format = ref<AddressFormat>('random')
const choiceError = ref('')
const formats = computed(() => [...new Set(store.domainOptions
    .filter(option => !domain.value || option.domain === domain.value)
    .flatMap(option => option.formats))])
const canConfirm = computed(() => !!store.mailbox?.expires_at && !store.optionsLoading && !store.rotating
    && formats.value.includes(format.value))
const { textElement: addressText, state: copyState, blocked: copyBlocked, copy: copyAddress } =
    useCopyText(() => store.mailbox?.email, () => store.mailbox?.id, () => store.isAdmin)
const copied = computed(() => copyState.value === 'copied')
const copyFocus = ref<HTMLButtonElement | null>(null)
const flight = ref(0)
let lastMailboxId = store.mailbox?.id

const permanent = computed(() => store.mailbox?.expires_at === null)
const rotationWarning = computed(() => store.rotationError && store.mailbox
    ? `${store.rotationError} ${labels.value.currentAvailable}`
    : store.rotationError)
const addressStatus = computed(() => {
    if (store.rotating) return labels.value.changing
    if (store.issuancePaused) return labels.value.paused
    return store.error ? labels.value.unavailable : labels.value.loading
})
const addressParts = computed(() => {
    const address = store.mailbox?.email ?? ''
    const separator = address.lastIndexOf('@')
    return { name: address.slice(0, separator), domain: address.slice(separator + 1) }
})
const dayMs = 24 * 60 * 60 * 1000
const remainingMs = computed(() => {
    if (!store.mailbox?.expires_at) return 0
    return Math.min(dayMs, Math.max(0, Date.parse(store.mailbox.expires_at) - props.now))
})
const remaining = computed(() => {
    const minutes = Math.ceil(remainingMs.value / 60000)
    const { hour, minute } = labels.value
    if (minutes < 60) return `${minutes} ${minute}`
    return `${Math.floor(minutes / 60)} ${hour} ${String(minutes % 60).padStart(2, '0')} ${minute}`
})
const expiryDate = computed(() => new Intl.DateTimeFormat(locale.value, {
    day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit',
}))
const fraction = computed(() => remainingMs.value / dayMs)
const secondHandAngle = computed(() => (Math.floor(props.now / 1000) % 60) * 6 + 'deg')
watch(formats, available => {
    if (!available.includes(format.value)) format.value = 'random'
})
watch([() => store.mailbox?.id, () => store.mailbox?.email], ([id]) => {
    dialog.value?.close()
    if (id === undefined) return
    if (lastMailboxId !== undefined && lastMailboxId !== id) flight.value++
    lastMailboxId = id
})

function loadOptions() {
    return guard.run('options', 1000, () => store.loadOptions())
}

function dismissDialog() {
    if (!store.rotating) dialog.value?.close()
}

function isBackdrop(event: MouseEvent) {
    // The native backdrop and the dialog's padding both target the dialog.
    if (!dialog.value || event.target !== dialog.value) return false
    const { left, right, top, bottom } = dialog.value.getBoundingClientRect()
    return event.clientX < left || event.clientX >= right || event.clientY < top || event.clientY >= bottom
}

function openRotation() {
    if (dialog.value?.open || !store.mailbox || store.rotating) return
    domain.value = ''
    format.value = 'random'
    choiceError.value = ''
    store.rotationError = ''
    dialog.value?.showModal()
    void loadOptions()
}

async function confirmRotation() {
    if (!canConfirm.value) return
    const from = router.currentRoute.value
    choiceError.value = ''
    const correction = await store.rotate({ domain: domain.value || undefined, format: format.value })
    if (correction) {
        choiceError.value = correction
        await nextTick()
        if (dialog.value?.open) (canConfirm.value ? domainSelect.value : cancelButton.value)?.focus()
        return
    }
    dialog.value?.close()
    await nextTick()
    if (store.mailbox && router.currentRoute.value === from) copyFocus.value?.focus({ preventScroll: true })
}
</script>

<template>
    <div class="address-grid">
        <section class="address-card" aria-labelledby="address-label">
            <AddressPlane :key="flight" :flying="flight > 0" />
            <h2 id="address-label"><AtSign aria-hidden="true" /> {{ permanent ? labels.permanent : labels.temporary }}</h2>
            <button v-if="store.mailbox" type="button" class="address-value address-copy" dir="ltr"
                :aria-label="`${labels.copyAddress} ${store.mailbox.email}`"
                :aria-disabled="copyBlocked || undefined" @click="copyAddress">
                <span ref="addressText">{{ addressParts.name }}<wbr>@{{ addressParts.domain }}</span>
            </button>
            <p v-else class="address-value address-status">{{ addressStatus }}</p>
            <div class="address-actions">
                <button ref="copyFocus" type="button" class="btn copy-btn" :class="{ copied }" :disabled="!store.mailbox" :aria-disabled="copyBlocked || undefined" @click="copyAddress">
                    <Copy class="copy-pages" aria-hidden="true" />
                    <Check class="copy-check" aria-hidden="true" />
                    <span :class="{ 'sizing-label': copied }">{{ labels.copy }}</span>
                    <span :class="{ 'sizing-label': !copied }">{{ labels.copied }}</span>
                </button>
                <button v-if="!permanent" type="button" class="btn change-btn" :disabled="!store.mailbox || store.rotating" @click="openRotation">
                    <Repeat2 aria-hidden="true" /> {{ labels.change }}
                </button>
                <RouterLink v-else-if="store.panelUrl && !store.isAdmin" class="btn change-btn" :to="store.panelUrl + '#auto-forwarding'">
                    <Forward aria-hidden="true" /> {{ labels.forwarding }}
                </RouterLink>
                <RouterLink v-if="permanent && store.panelUrl && !store.isAdmin && store.mailbox?.search_enabled"
                    class="btn change-btn" :to="store.panelUrl + '#q'">
                    <Search aria-hidden="true" /> {{ labels.search }}
                </RouterLink>
            </div>
            <span class="visually-hidden" role="status">{{ copied ? labels.addressCopied : '' }}</span>
            <MailboxWarning :message="copyState === 'manual' ? labels.manualCopy : ''" />
            <MailboxWarning :message="rotationWarning" @dismiss="store.rotationError = ''" />
        </section>
        <section class="expiry-card" aria-labelledby="expiry-label">
            <h2 id="expiry-label">{{ permanent ? labels.mailboxType : labels.timeLeft }}</h2>
            <div class="expiry-details">
                <div class="expiry-dial" aria-hidden="true" :style="{ '--time-left': (permanent ? 1 : fraction || 0) + 'turn' }">
                    <InfinityIcon v-if="permanent" />
                    <svg v-else-if="store.mailbox" class="expiry-clock" viewBox="0 0 24 24" fill="none"
                        stroke="currentColor" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="10" stroke-width="1.6" />
                        <path d="M8.6 9.5 12 12l4.7-3.6" stroke-width="1.8" />
                        <path class="expiry-second-hand" d="M12 14v-9.7" stroke-width="1.1"
                            :style="{ '--second-angle': secondHandAngle }" />
                        <circle cx="12" cy="12" r="1.2" fill="currentColor" stroke="none" />
                    </svg>
                    <Clock3 v-else />
                </div>
                <div class="expiry-value">
                    <strong>{{ permanent ? labels.noExpiry : store.mailbox ? remaining : '—' }}</strong>
                    <span v-if="store.mailbox?.expires_at">{{ labels.until }} {{ expiryDate.format(new Date(store.mailbox.expires_at)) }}</span>
                    <span v-else-if="permanent">{{ labels.signIn }}</span>
                </div>
            </div>
        </section>
    </div>
    <dialog v-if="!permanent" ref="dialog" class="modal" aria-labelledby="reset-title" aria-describedby="reset-description"
        @cancel.prevent="dismissDialog" @pointerdown="pressedBackdrop = isBackdrop($event)"
        @click.self="pressedBackdrop && isBackdrop($event) && dismissDialog()">
        <div class="modal-heading">
            <h2 id="reset-title" class="icon-heading">
                <Repeat2 aria-hidden="true" />
                {{ labels.confirmChange }}
            </h2>
            <button type="button" class="icon-button modal-close" :aria-label="labels.close" :disabled="store.rotating" @click="dismissDialog">
                <X aria-hidden="true" />
            </button>
        </div>
        <p id="reset-description">{{ labels.changeWarning }}</p>
        <form @submit.prevent="guard.run('rotate', 1000, confirmRotation)">
            <div class="address-field">
                <div>
                    <label for="address-domain">{{ labels.domain }}</label>
                    <span class="domain-loading" :class="{ 'sizing-label': !store.optionsLoading }" role="status">{{ labels.loadingDomains }}</span>
                </div>
                <select id="address-domain" ref="domainSelect" v-model="domain" :disabled="domainsDisabled">
                    <option value="">{{ labels.randomDomain }}</option>
                    <option v-for="(option, index) in store.domainOptions" :key="option.domain" :value="option.domain">
                        {{ labels.domain }} {{ index + 1 }}
                    </option>
                </select>
                <ChevronDown aria-hidden="true" />
            </div>
            <div class="address-field">
                <label for="address-format">{{ labels.nameFormat }}</label>
                <select id="address-format" v-model="format" :disabled="store.optionsLoading || store.rotating || !formats.length">
                    <option v-for="item in formats" :key="item" :value="item">
                        {{ item === 'words' ? labels.words : labels.random }}
                    </option>
                </select>
                <ChevronDown aria-hidden="true" />
            </div>
            <p v-if="format === 'words'" class="address-example">{{ labels.example }} — <bdi>mint.fox@inbox.test</bdi></p>
            <p v-if="choiceError" role="alert">{{ choiceError }}</p>
            <p v-if="store.optionsError" role="alert">{{ store.optionsError }}
                <button type="button" class="text-btn" :aria-disabled="guard.blocked('options') || undefined" @click="loadOptions">{{ labels.retry }}</button>
            </p>
            <p v-else-if="!store.optionsLoading && !store.domainOptions.length && !choiceError" role="status">{{ labels.noDomains }}</p>
            <div class="modal-actions">
                <button ref="cancelButton" autofocus type="button" class="btn neutral-btn" :disabled="store.rotating" @click="dismissDialog">{{ labels.cancel }}</button>
                <button type="submit" class="btn solid-btn rotate-submit" :disabled="!canConfirm" :aria-disabled="guard.blocked('rotate') || undefined">
                    <span :class="{ 'sizing-label': store.rotating }">{{ labels.change }}</span>
                    <span :class="{ 'sizing-label': !store.rotating }">{{ labels.changing }}</span>
                </button>
            </div>
        </form>
    </dialog>
</template>

<style scoped>
.copy-btn { display: inline-grid; }
.copy-btn.btn:is(:hover, :active) { transform: none; }
.copy-btn:focus-visible > span { text-decoration: underline; text-underline-offset: .2em; }
.copy-btn > svg { grid-area: 1 / 1; }
.copy-btn > span { grid-area: 1 / 2; text-align: start; }
.copy-check { opacity: 0; stroke-dasharray: 24; stroke-dashoffset: -24; }
.copied .copy-pages { opacity: 0; transform: scale(.7); }
.copied .copy-check { opacity: 1; stroke-dashoffset: 0; }
.modal { --action-spacing: 28px; padding-bottom: var(--action-spacing); }
.address-field { display: grid; gap: 6px; margin-bottom: 22px; font-size: 14px; font-weight: 600; }
.domain-loading { margin-inline-start: .5em; color: var(--mm-muted); font-weight: 400; }
.address-field select, .address-field > svg { grid-area: 2 / 1; }
.address-field select {
    appearance: none; width: 100%; min-width: 0; height: 40px; padding-block: 0; padding-inline: 12px 38px;
    align-items: center; cursor: pointer; -webkit-tap-highlight-color: transparent;
    font: inherit; font-weight: 400; color: var(--mm-ink); background: var(--mm-surface);
    border: 1px solid color-mix(in srgb, var(--mm-muted) 68%, var(--mm-surface)); border-radius: 10px;
}
.address-field > svg {
    place-self: center end; margin-inline-end: 12px; pointer-events: none;
    width: 16px; height: 16px; stroke-width: 2.25; color: var(--mm-muted);
}
.address-field select:disabled { cursor: default; background: var(--mm-canvas); border-color: var(--mm-line); color: var(--mm-muted); }
.address-field select:disabled + svg { opacity: .52; }
@media (hover: hover) {
    .address-field select:enabled:hover { border-color: var(--mm-primary); }
}
.address-field select:focus-visible { outline: 2px solid var(--mm-focus); outline-offset: -2px; }
.address-field select:open { border-color: var(--mm-primary); }
.address-field select:open + svg { color: var(--mm-primary); transform: rotate(180deg); }
@supports (appearance: base-select) and selector(select::picker(select)) {
    .address-field select, .address-field select::picker(select) { appearance: base-select; }
    .address-field select::picker-icon { display: none; }
    .address-field select::picker(select) {
        position-try-order: normal; margin-block: 6px; padding: 4px; max-height: min(16rem, 40dvh); overscroll-behavior: contain;
        border: 1px solid transparent; border-radius: 12px; background: var(--mm-surface); color: var(--mm-ink);
        box-shadow: 0 0 0 1px oklch(0 0 0 / .06), 0 2px 4px #2521420a, 0 8px 24px #2521421a;
    }
    .address-field option {
        min-height: 30px; padding: 5px 8px; border-radius: 7px; background: transparent; cursor: pointer;
    }
    .address-field option::checkmark { order: 1; margin-inline-start: auto; }
    @media (hover: hover) {
        .address-field option:hover { background: var(--mm-canvas); }
    }
    .address-field option:checked { color: var(--mm-focus); background: var(--mm-primary-soft); font-weight: 600; }
    .address-field option:focus-visible:not(:checked) { outline: 2px solid var(--mm-focus); outline-offset: -2px; }
}
@media (any-pointer: coarse) {
    .modal { --action-spacing: 36px; }
    .address-field { margin-bottom: 28px; }
    .address-field select { height: 44px; }
    .address-field option { min-height: 36px; }
}
.address-example { overflow-wrap: anywhere; }
.modal-actions { margin-top: var(--action-spacing); }
.modal-actions .btn:is(:hover, :active) { transform: none; }
.rotate-submit { display: inline-grid; }
.rotate-submit > span { grid-area: 1 / 1; }
.sizing-label { visibility: hidden; }
@media (max-width: 350px) {
    .modal { padding-inline: 16px; }
    .modal .icon-heading { font-size: 20px; }
    .modal .icon-heading > svg { display: none; }
}
@container (width > 550px) {
    .address-value { max-width: 71%; }
}
.expiry-dial .expiry-clock {
    width: min(62%, 32px);
    height: auto;
}
.expiry-second-hand {
    stroke: #9063b9;
    transform-origin: 12px 12px;
    transform: rotate(180deg);
}
@media (prefers-reduced-motion: no-preference) {
    .copy-pages { transition: opacity .18s ease, transform .22s ease; }
    .copy-check { transition: opacity .18s ease, stroke-dashoffset .32s ease-in-out; }
    .expiry-second-hand { transform: rotate(var(--second-angle)); }
}
</style>
