import { computed, inject, ref, watch, type InjectionKey, type Ref } from 'vue'
import type { PanelUser } from './types'

export const panelDomainsKey: InjectionKey<Ref<boolean>> = Symbol('panelDomains')

export function useDomainPreference(user: Ref<PanelUser | null>) {
    const key = computed(() => user.value && `mailmm:domains:${user.value.is_admin ? 'admin' : 'owner'}:${user.value.id}`)
    const visible = ref(false)
    watch(key, name => {
        try {
            visible.value = name !== null && window.localStorage.getItem(name) === '1'
        } catch {
            visible.value = false
        }
    }, { immediate: true, flush: 'sync' })

    // Only explicit toggles persist. Unloading the panel also clears the current user.
    return computed({
        get: () => visible.value,
        set(show: boolean) {
            const name = key.value
            if (!name) return
            visible.value = show
            try {
                if (show) window.localStorage.setItem(name, '1')
                else window.localStorage.removeItem(name)
            } catch {
                // Keep the toggle usable when browser storage is blocked.
            }
        },
    })
}

export function usePanelDomains() {
    return inject(panelDomainsKey, () => ref(false), true)
}
