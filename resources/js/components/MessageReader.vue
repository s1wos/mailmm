<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { ArrowLeft, Copy, Download, Forward, Paperclip } from '@lucide/vue'
import { RouterLink } from 'vue-router'
import { readerText } from '../i18n/reader'
import { locale } from '../locale'
import type { EmailMessage, MessageSummary } from '../model/types'
import { manualForwardBlockMessage } from '../panel/forwarding'
import MailboxWarning from './MailboxWarning.vue'
import MessageFolderAction from './MessageFolderAction.vue'
import PlainMailBody from './PlainMailBody.vue'
import HtmlMailBody from './HtmlMailBody.vue'
import { useEmailStore } from '../stores/emailStore'
import { useActionGuard } from '../useActionGuard'
import { useCopyText } from '../useCopyText'
import { findVerificationCode } from './verificationCode'

const props = defineProps<{ summary: MessageSummary, message: EmailMessage | null, error: string }>()
defineEmits<{ back: [], retry: [] }>()
const mailbox = useEmailStore()
const actions = useActionGuard(() => mailbox.isAdmin)
const date = computed(() => new Intl.DateTimeFormat(locale.value, { dateStyle: 'long', timeStyle: 'short' }))
const decimals = computed(() => new Intl.NumberFormat(locale.value, { maximumFractionDigits: 1 }))
const message = computed(() => props.message?.id === props.summary.id ? props.message : null)
const temporary = computed(() => !!mailbox.mailbox?.expires_at)
const readerKey = computed(() => `${mailbox.mailbox?.id}:${props.summary.id}:${temporary.value}`)
const visibleBody = ref<string | null>(null)
const textOnly = ref(false)
watch([readerKey, () => message.value?.html_preview], () => {
    visibleBody.value = null
    textOnly.value = false
}, { flush: 'sync' })

function onVisibleText(text: string, html: string) {
    if (html === message.value?.html_preview) visibleBody.value = text
}

const code = computed(() => {
    const letter = message.value
    if (!temporary.value || !letter || props.error) return null
    if (!letter.html_preview) return findVerificationCode(letter.subject, letter.body_text, null)
    if (visibleBody.value === null) return null
    if (textOnly.value) {
        const alternatives = [visibleBody.value, letter.alternative_text].filter(Boolean).join('\n')
        return findVerificationCode(letter.subject, letter.body_text, alternatives)
    }
    return findVerificationCode(letter.subject, visibleBody.value, letter.alternative_text ?? null)
})
const { textElement: codeText, state: copyState, blocked: copyBlocked, copy: copyCode } =
    useCopyText(() => code.value, () => readerKey.value, () => mailbox.isAdmin)

function fileSize(size: number) {
    if (size < 1024) return size + ' ' + readerText.value.bytes
    if (size < 1024 * 1024) return decimals.value.format(size / 1024) + ' ' + readerText.value.kilobytes
    return decimals.value.format(size / (1024 * 1024)) + ' ' + readerText.value.megabytes
}
</script>

<template>
    <article class="reader" aria-labelledby="letter-subject">
        <button type="button" class="text-btn reader-back" @click="$emit('back')"><ArrowLeft /> {{ readerText.back }}</button>
        <h3 id="letter-subject" tabindex="-1">{{ (message?.subject ?? summary.subject) || readerText.noSubject }}</h3>
        <dl class="letter-meta">
            <dt>{{ readerText.from }}</dt><dd>{{ (message?.from ?? summary.from) || readerText.unknownSender }}</dd>
            <dt>{{ readerText.received }}</dt><dd><time :datetime="summary.received_at">{{ date.format(new Date(summary.received_at)) }}</time></dd>
        </dl>
        <MessageFolderAction v-if="message?.can_manage_trash && message.reset_revision !== undefined && message.folder === 'inbox'"
            :key="message.id" :id="message.id" :folder="message.folder" :revision="message.reset_revision"
            button-class="btn neutral-btn" :refresh="mailbox.rereadFolder" />
        <div v-if="code" class="verification-code">
            <strong ref="codeText" dir="ltr">{{ code }}</strong>
            <button type="button" class="text-btn" :aria-disabled="copyBlocked || undefined" @click="copyCode">
                <Copy aria-hidden="true" /> {{ copyState === 'copied' ? readerText.copied : readerText.copyCode }}
            </button>
            <span role="status" :class="{ 'visually-hidden': copyState !== 'manual' }">{{
                copyState === 'manual' ? readerText.manualCopy
                    : copyState === 'copied' ? readerText.codeCopied : ''
            }}</span>
        </div>
        <MailboxWarning :message="error" />
        <button v-if="error" type="button" class="text-btn" @click="$emit('retry')">{{ readerText.retry }}</button>
        <p v-else-if="!message" role="status" class="letter-body">{{ readerText.loading }}</p>
        <HtmlMailBody v-else-if="message.html_preview" :key="readerKey" v-model:text-only="textOnly"
            :html="message.html_preview" :plain-text="message.body_text"
            :read-visible-text="temporary" @visible-text="onVisibleText" />
        <p v-else class="letter-body"><PlainMailBody :text="message.body_text?.trim() || readerText.empty" /></p>
        <div v-if="message?.attachments.length" class="attachments">
            <h4><Paperclip /> {{ readerText.attachments }} · {{ message.attachments.length }}</h4>
            <ul>
                <li v-for="file in message.attachments" :key="file.url">
                    <a :href="file.url" :download="file.filename" :aria-disabled="actions.blocked(file.url) || undefined"
                        @click="actions.run(file.url, 1000, () => true) || $event.preventDefault()">
                        <span>{{ file.filename || readerText.attachment }}</span>
                        <small v-if="file.size !== null">{{ fileSize(file.size) }}</small>
                        <Download :aria-label="readerText.download" />
                    </a>
                </li>
            </ul>
        </div>
        <RouterLink v-if="message?.forwarding?.available" class="text-btn forward-link" :to="'/admin/messages/' + message.id + '#forward'">
            <Forward aria-hidden="true" /> {{ readerText.forward }}
        </RouterLink>
        <p v-else-if="message?.forwarding?.reason" class="forward-hint">{{ manualForwardBlockMessage(message.forwarding.reason, locale) }}</p>
    </article>
</template>

<style scoped>
.verification-code { display: flex; flex-wrap: wrap; align-items: center; gap: .25rem .8rem; }
.verification-code strong { font-variant-numeric: tabular-nums; }
.verification-code button { min-height: 44px; }
.forward-link { margin-top: 1rem; min-height: 44px; }
.forward-hint { margin-top: 1rem; color: var(--mm-muted); font-size: .875rem; }
</style>
