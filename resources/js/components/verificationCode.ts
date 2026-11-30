const hint = [
    /код\s+(?:для\s+)?(?:входа|подтверждения|авторизации|доступа|проверки)/,
    /(?:проверочный|одноразовый)\s+(?:код|пароль)|ваш\s+код/,
    /(?:verification|confirmation|security|authentication|login|sign[- ]in|access)\s+code/,
    /one[- ]time\s+(?:password|passcode|code)|your\s+code|\(otp\)|otp/,
].map(pattern => pattern.source).join('|')

const hintBefore = new RegExp(String.raw`(?<![\p{L}\p{N}_])(?:${hint})(?:\s+is)?\s*(?:[:=#–—-]\s*)?$`, 'iu')
const hintAfter = new RegExp(String.raw`^\s*(?:is\s+(?:(?:your|the)\s+)?|[–—-]\s*(?:это\s+)?(?:(?:ваш|your)\s+)?)(?:${hint})(?![\p{L}\p{N}_])`, 'iu')
const contextLength = 100

function withoutAddresses(text: string | null): string {
    const address = /@|:\/\/|^www\.|\.\p{L}{2,63}(?::\d+)?[/?#]/iu
    return (text ?? '').replace(/\S+/gu, word => address.test(word) ? '\0' : word)
}

function collectCodes(text: string, codes: Set<string>, subjectLabelsBody = false): void {
    const labeledStart = subjectLabelsBody ? text.search(/\S/u) : -1
    const numbers = /(?<![\p{L}\p{N}_+@./-])\d{4,8}(?:(?:\s+(?:или|or|и|and)\s+|,\s+)\d{4,8})*(?![\p{L}\p{N}_+@/#-]|[.,]\p{N}|\.\p{L})/giu
    for (const match of text.matchAll(numbers)) {
        const end = match.index + match[0].length
        const before = text.slice(Math.max(0, match.index - contextLength), match.index)
        const after = text.slice(end, end + contextLength)
        // Reject digit groups inside formatted phone numbers, dates and split codes.
        if (/\d[ \t\u00a0()/-]+$/u.test(before) || /^[ \t\u00a0()/-]+\d/u.test(after)) continue
        if (match.index !== labeledStart && !hintBefore.test(before) && !hintAfter.test(after)) continue
        for (const code of match[0].matchAll(/\d+/g)) codes.add(code[0])
        if (codes.size > 1) return
    }
}

export function findVerificationCode(
    subject: string | null,
    visibleBody: string | null,
    alternativeBody: string | null,
): string | null {
    const codes = new Set<string>()
    const title = withoutAddresses(subject)
    collectCodes(title, codes)
    // A subject ending in a hint can label the first number in the body.
    const subjectLabelsBody = hintBefore.test(title)
    collectCodes(withoutAddresses(visibleBody), codes, subjectLabelsBody)
    if (codes.size !== 1) return null

    collectCodes(withoutAddresses(alternativeBody), codes, subjectLabelsBody)
    return codes.size === 1 ? [...codes][0] : null
}
