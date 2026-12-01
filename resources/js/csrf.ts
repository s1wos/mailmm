export function csrfHeaders(): Record<string, string> {
    const cookies = globalThis.document?.cookie ?? ''
    const cookie = cookies.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)
    if (cookie) return { 'X-XSRF-TOKEN': decodeURIComponent(cookie[1]) }
    const renewals = [...cookies.matchAll(/(?:^|;\s*)XSRF-TOKEN_active_(\d+)=([^;]+)/g)]
    const latest = renewals.sort((a, b) => Number(b[1]) - Number(a[1]))[0]
    if (latest) return { 'X-XSRF-TOKEN': decodeURIComponent(latest[2]) }
    return { 'X-CSRF-TOKEN': globalThis.document?.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '' }
}
