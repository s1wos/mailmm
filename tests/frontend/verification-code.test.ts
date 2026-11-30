import assert from 'node:assert/strict'
import { test } from 'node:test'
import { findVerificationCode } from '../../resources/js/components/verificationCode.ts'

test('recognizes a labeled code in the subject and preserves leading zeroes', () => {
    assert.equal(findVerificationCode('Заказ №98765. Код для входа 004219', '', ''), '004219')
})

test('recognizes Russian and English hints on either side of the digits', () => {
    for (const [text, code] of [
        ['Код подтверждения:\n0123', '0123'],
        ['Код подтверждения: 004219. 10 минут до истечения.', '004219'],
        ['Your one-time password is: 00012345.', '00012345'],
        ['004219 is your verification code.', '004219'],
        ['0007 — ваш код для входа.', '0007'],
    ]) {
        assert.equal(findVerificationCode(null, text, null), code)
    }
    assert.equal(findVerificationCode('Your verification code', '004219', null), '004219')
})

test('deduplicates codes across the subject, rendered body and text alternative', () => {
    assert.equal(findVerificationCode('OTP: 004219', 'Код подтверждения: 004219', 'Your code: 004219'), '004219')
    assert.equal(findVerificationCode('OTP: 004219', 'Код подтверждения: 004219', 'Your code: 5678'), null)
    assert.equal(findVerificationCode(null, 'Код подтверждения: 004219', 'OTP: 004219. OTP: 5678.'), null)
    assert.equal(findVerificationCode(null, 'Письмо без видимого кода', 'OTP: 5678'), null)
    assert.equal(findVerificationCode(null, 'OTP: 1111. OTP: 2222.', null), null)
    assert.equal(findVerificationCode(null, 'Код для входа: 1111 или 2222', null), null)
})

test('ignores unrelated numbers, contact information, dates and unsupported code formats', () => {
    for (const text of [
        '', '004219', 'Заказ №98765', 'Order code: 98765',
        'OTP: +7 (495) 123-45-67', 'Verification code: 1234 567 890', 'OTP: 1234 (567) 890',
        'OTP: https://example.test/?label=OTP:123456', 'example.test/OTP:123456', 'OTP: 004219@example.test',
        'Код для входа: 2026-11-30', 'OTP: 2026.11.30', 'OTP: 30/11/2026',
        'OTP: 123', 'OTP: 123456789', 'OTP: AB1234', 'OTP: 1234RU', 'OTP: X-1234',
        'OTP: 1234-5678', 'OTP: 1234 5678', 'OTP: 1234 / 5678', 'OTP: 12 34', 'OTP: A_1234',
    ]) {
        assert.equal(findVerificationCode(null, text, null), null, text)
    }
    assert.equal(findVerificationCode(null, null, null), null)
})
