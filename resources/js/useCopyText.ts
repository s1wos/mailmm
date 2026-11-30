import { computed, onBeforeUnmount, ref, watch } from 'vue'

export function useCopyText(
    text: () => string | null | undefined,
    context: () => string | number | undefined,
    isAdmin: () => boolean,
) {
    const textElement = ref<HTMLElement | null>(null)
    const state = ref<'idle' | 'writing' | 'copied' | 'manual'>('idle')
    const blocked = computed(() => state.value === 'writing' || (!isAdmin() && state.value !== 'idle'))
    let version = 0
    let feedbackTimer: number | undefined

    function reset() {
        version++
        clearTimeout(feedbackTimer)
        state.value = 'idle'
    }
    watch([context, text], reset, { flush: 'sync' })
    onBeforeUnmount(reset)

    async function copy() {
        const value = text()
        if (!value || blocked.value) return
        const attempt = ++version
        clearTimeout(feedbackTimer)
        state.value = 'writing'
        try {
            await navigator.clipboard.writeText(value)
            if (attempt !== version) return
            state.value = 'copied'
        } catch {
            if (attempt !== version) return
            if (!textElement.value) {
                state.value = 'idle'
                return
            }
            const range = document.createRange()
            range.selectNodeContents(textElement.value)
            const selection = window.getSelection()
            selection?.removeAllRanges()
            selection?.addRange(range)
            state.value = 'manual'
            try {
                if (document.execCommand('copy')) state.value = 'copied'
            } catch {}
        }
        feedbackTimer = window.setTimeout(() => { state.value = 'idle' }, 2000)
    }

    return { textElement, state, blocked, copy }
}
