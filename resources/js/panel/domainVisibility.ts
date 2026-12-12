import { inject, ref, type InjectionKey, type Ref } from 'vue'

export const panelDomainsKey: InjectionKey<Ref<boolean>> = Symbol('panelDomains')

export function usePanelDomains() {
    return inject(panelDomainsKey, () => ref(false), true)
}
