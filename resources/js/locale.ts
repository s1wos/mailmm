import { computed, ref } from 'vue'

type Locale = 'ru' | 'en'

const preference = ref<Locale>(globalThis.document?.documentElement?.dataset?.publicLocale === 'en' ? 'en' : 'ru')
const inPanel = ref(false)

export const locale = computed(() => inPanel.value ? 'ru' : preference.value)

export function setPanelLocale(panel: boolean) {
    inPanel.value = panel
}

export function setLocale(language: Locale) {
    preference.value = language
    if (typeof document === 'undefined') return
    try {
        const secure = document.location?.protocol === 'https:' ? '; Secure' : ''
        document.cookie = `mailmm_locale=${language}; Max-Age=31536000; Path=/; SameSite=Lax${secure}`
    } catch {
        // The open page can still switch languages when cookies are blocked.
    }
}

export function localized<T>(translations: { ru: T, en: NoInfer<T> }) {
    return computed(() => translations[locale.value])
}
