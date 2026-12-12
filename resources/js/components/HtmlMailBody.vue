<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { readerText } from '../i18n/reader'
import { splitMailLinks } from './mailLinks'
import PlainMailBody from './PlainMailBody.vue'

const props = defineProps<{ html: string, plainText?: string | null, readVisibleText?: boolean }>()
const textOnly = defineModel<boolean>('textOnly', { default: false })
const emit = defineEmits<{ 'visible-text': [text: string, html: string] }>()
const frame = ref<HTMLIFrameElement | null>(null)

const source = computed(() => {
    const proxy = typeof window === 'undefined' ? '' : window.location.origin + '/mail-images/'
    const policy = `default-src 'none'; style-src 'unsafe-inline'; img-src data: ${proxy}; base-uri 'none'; form-action 'none'`
    return `<!doctype html><html><head><meta charset="utf-8">
        <meta http-equiv="Content-Security-Policy" content="${policy}">
        <meta name="referrer" content="no-referrer">
        <meta http-equiv="x-dns-prefetch-control" content="off">
        <style>
            html { overflow-wrap: anywhere; }
            body { margin: 0; display: flow-root; color: #202124; background: white; font: 15px/1.5 Arial, sans-serif; }
            img, table { max-width: 100%; }
            pre { white-space: pre-wrap; }
        </style></head><body>${props.html}</body></html>`
})

function linkifyText(doc: Document) {
    const walker = doc.createTreeWalker(doc.body, NodeFilter.SHOW_TEXT)
    const nodes: Text[] = []
    while (walker.nextNode()) {
        const node = walker.currentNode as Text
        if (/https?:\/\//i.test(node.data) && !node.parentElement?.closest('a, style, title')) nodes.push(node)
    }
    for (const node of nodes) {
        const parts = splitMailLinks(node.data)
        if (!parts.some(part => part.href)) continue
        const fragment = doc.createDocumentFragment()
        for (const part of parts) {
            if (!part.href) {
                fragment.append(part.text)
                continue
            }
            const link = doc.createElement('a')
            link.href = part.href
            link.textContent = part.text
            link.target = '_blank'
            link.rel = 'noopener noreferrer'
            fragment.append(link)
        }
        node.replaceWith(fragment)
    }
}

function visibleText(doc: Document): string {
    const root = doc.documentElement
    const view = doc.defaultView
    if (!view || !root.getClientRects().length) return ''

    // innerText includes transparent and fully clipped preheaders. Keep native inline and block
    // spacing while excluding their text, without changing sender styles or detaching elements.
    const omitted: [Text, string][] = []
    const pending: Element[] = [root]
    const clipped = ['hidden', 'clip']
    while (pending.length) {
        const element = pending.pop()!
        const style = view.getComputedStyle(element)
        if (style.display === 'none') continue
        const box = style.display !== 'inline' && style.display !== 'contents'
        if (style.opacity === '0'
            || (box && clipped.includes(style.overflowY) && element.clientHeight === 0)
            || (box && clipped.includes(style.overflowX) && element.clientWidth === 0)) {
            const walker = doc.createTreeWalker(element, NodeFilter.SHOW_TEXT)
            while (walker.nextNode()) {
                const node = walker.currentNode as Text
                if (node.parentElement?.localName !== 'style') omitted.push([node, node.data])
            }
            continue
        }
        for (let child = element.lastElementChild; child; child = child.previousElementSibling) pending.push(child)
    }

    try {
        for (const [node] of omitted) node.data = ''
        return root.innerText
    } finally {
        for (const [node, original] of omitted) node.data = original
    }
}

function prepareBody(element: HTMLIFrameElement, doc: Document) {
    linkifyText(doc)
    const resize = () => {
        if (frame.value !== element) return
        // Measure from a stable viewport. Sender CSS can size blocks in vh or percentages.
        element.style.height = '150px'
        const height = Math.max(doc.body.scrollHeight, doc.body.getBoundingClientRect().height, 1)
        element.style.height = Math.min(12000, Math.ceil(height)) + 'px'
    }
    resize()
    if (props.readVisibleText) {
        emit('visible-text', visibleText(doc), props.html)
    }
    const observer = new ResizeObserver(resize)
    observer.observe(doc.body)
    return observer
}

watch(frame, (element, _, onCleanup) => {
    if (!element) return
    let nextFrame = 0
    let observer: ResizeObserver | undefined
    function waitForDocument() {
        if (!element || frame.value !== element) return
        const doc = element.contentDocument
        // The frame starts with about:blank. Its srcdoc is ready to measure before images finish loading.
        if (doc?.URL !== 'about:srcdoc' || doc.readyState === 'loading' || !doc.body) {
            nextFrame = requestAnimationFrame(waitForDocument)
            return
        }
        observer = prepareBody(element, doc)
    }
    waitForDocument()
    onCleanup(() => {
        cancelAnimationFrame(nextFrame)
        observer?.disconnect()
    })
}, { flush: 'post' })
</script>

<template>
    <div class="formatted-mail">
        <button v-if="plainText?.trim()" type="button" class="version-switch" @click="textOnly = !textOnly">
            {{ textOnly ? readerText.showHtml : readerText.showText }}
        </button>
        <div v-if="textOnly && plainText?.trim()" class="plain-version"><PlainMailBody :text="plainText" /></div>
        <iframe v-else :key="html" ref="frame" :title="readerText.content" sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox"
            referrerpolicy="no-referrer" :srcdoc="source" />
    </div>
</template>

<style scoped>
.formatted-mail { min-width: 0; margin-block: 1.2rem; padding-top: 1rem; border-top: 1px solid var(--mm-line); }
.version-switch { min-height: 44px; margin-bottom: .4rem; padding: 0; border: 0; background: none; color: var(--mm-primary); font: inherit; text-decoration: underline; cursor: pointer; }
.plain-version { white-space: pre-wrap; overflow-wrap: anywhere; }
iframe { display: block; width: 100%; height: 150px; border: 0; background: white; color-scheme: light; }
</style>
