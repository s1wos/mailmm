import assert from 'node:assert/strict'
import { test } from 'node:test'
import { csrfHeaders } from '../../resources/js/csrf.ts'

test('CSRF uses the current login before any renewal and otherwise uses the latest renewal', t => {
    const document = { cookie: 'XSRF-TOKEN_active_200=latest%3D; XSRF-TOKEN_active_100=older' }
    Object.assign(globalThis, { document })
    t.after(() => { Reflect.deleteProperty(globalThis, 'document') })
    assert.deepEqual(csrfHeaders(), { 'X-XSRF-TOKEN': 'latest=' })
    document.cookie += '; XSRF-TOKEN=new-login'
    assert.deepEqual(csrfHeaders(), { 'X-XSRF-TOKEN': 'new-login' })
})
