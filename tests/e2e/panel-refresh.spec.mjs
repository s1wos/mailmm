import { expect } from '@playwright/test'
import { login, test } from './stack.mjs'

test('an admin can reopen the archive after the short session expires until signing out', async ({ context, page, stack }) => {
    const archive = stack.url + '/admin/archive'
    const refreshCookies = async () => (await context.cookies()).filter(cookie => cookie.name.startsWith('mailmm_session_refresh_'))
    await login(page, stack.url, stack.admin)
    const [refresh] = await refreshCookies()
    expect(refresh?.path).toBe('/admin')
    expect(refresh.httpOnly).toBe(true)
    expect(Math.abs(refresh.expires - Date.now() / 1000 - 30 * 86400)).toBeLessThan(120)

    await page.goto('about:blank')
    await context.clearCookies({ name: /^(?:mailmm_session|XSRF-TOKEN)(?:_active_\d+)?$/ })
    await page.goto(archive)
    await expect(page.getByRole('heading', { name: 'Архив писем' })).toBeVisible()
    await expect(page).toHaveURL(archive)
    expect((await refreshCookies()).length).toBeGreaterThan(0)

    await page.getByRole('button', { name: 'Выйти' }).first().click()
    await expect(page.getByRole('button', { name: 'Войти' })).toBeVisible()
    expect((await refreshCookies()).length).toBe(0)
    await page.goto(archive)
    await expect(page).toHaveURL(stack.url + '/admin/login')
})
