import { expect } from '@playwright/test'
import { login, test } from './stack.mjs'

test.use({ channel: process.env.PLAYWRIGHT_CHANNEL || undefined })

test('admin can check a test recipient in the archive without issuing a mailbox', async ({ page, stack }) => {
    await login(page, stack.url, stack.admin)
    await page.getByRole('link', { name: 'Настройки', exact: true }).click()
    const check = page.locator('.domain-info details').first()
    const registered = page.waitForResponse(response => response.request().method() === 'POST'
        && /\/admin\/settings\/domains\/\d+\/checks$/.test(response.url()) && response.ok())
    await check.locator('summary').click()
    const { recipient } = await (await registered).json()
    await expect(check.locator('code[aria-live]')).toHaveText(recipient)
    await expect(check.locator('time')).toBeVisible()
    await page.setViewportSize({ width: 360, height: 800 })
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(360)
    await check.getByRole('link', { name: 'Найти письмо в архиве' }).click()
    await expect(page).toHaveURL(url => url.pathname === '/admin/archive'
        && url.searchParams.get('recipient') === recipient && url.searchParams.size === 1)
    await expect(page.getByLabel('Поиск по теме или получателю')).toHaveValue(recipient)
    await expect(page.getByText('Для этого адреса писем пока нет')).toBeVisible()
})

test('a failed change restores the domain policy without touching issuance or a neighbouring draft', async ({ page, stack }) => {
    await login(page, stack.url, stack.admin)
    await page.getByRole('link', { name: 'Настройки', exact: true }).click()
    const row = page.locator('.domain-settings li').first()
    const policy = row.getByRole('checkbox')
    const previous = await policy.isChecked()
    const draft = page.getByLabel('Новый домен')
    await draft.fill('draft.test')
    await page.route(/\/admin\/settings\/domains\/\d+$/, async route => {
        expect(route.request().method()).toBe('PATCH')
        expect(route.request().postDataJSON()).toEqual({ reject_unknown: previous ? '0' : '1' })
        await route.fulfill({ status: 503, json: {} })
    }, { times: 1 })
    await policy.click()
    await expect(row.getByRole('alert')).toBeVisible()
    await expect(policy).toBeChecked({ checked: previous })
    await expect(draft).toHaveValue('draft.test')
})
