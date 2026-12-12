import { expect } from '@playwright/test'
import { expectRealtimeMailbox, openRealtimeMailbox, test } from './stack.mjs'

test.use({
    channel: process.env.PLAYWRIGHT_CHANNEL || undefined,
    launchOptions: { ignoreDefaultArgs: ['--hide-scrollbars'] },
    viewport: { width: 390, height: 640 },
})
test.setTimeout(90_000)

async function seedMailbox(page, stack, count) {
    await openRealtimeMailbox(page, stack.url)
    const address = await page.locator('.address-value').textContent()
    stack.seedInbox(address, count, 'History letter')
    await page.reload()
    await expectRealtimeMailbox(page)
    return address
}

function letter(page, number) {
    return page.locator('.letter-list button').filter({ has: page.getByText('History letter ' + number, { exact: true }) })
}

const reader = page => page.locator('#letter-subject')
const top = element => element.getBoundingClientRect().top

test('help and about have the same workspace bounds as the inbox', async ({ page, stack }) => {
    for (const viewport of [{ width: 1920, height: 1080 }, { width: 390, height: 915 }]) {
        await page.setViewportSize(viewport)
        await openRealtimeMailbox(page, stack.url)
        const workspace = page.locator('.workspace-shell')
        const inboxBounds = await workspace.boundingBox()

        for (const path of ['/help', '/about']) {
            await page.goto(stack.url + path)
            await expect(page.locator('.info-page')).toBeVisible()
            expect(await workspace.boundingBox(), path).toEqual(inboxBounds)
        }
    }
})

test('empty inbox fits both standard and expanded desktop viewports', async ({ page, stack }) => {
    await openRealtimeMailbox(page, stack.url)
    await expect(page.getByText('Писем пока нет')).toBeVisible()
    await page.evaluate(() => document.fonts.ready)

    // Doubling the CSS viewport dimensions models the layout at 50% browser zoom.
    for (const viewport of [{ width: 1536, height: 736 }, { width: 3072, height: 1472 }]) {
        await page.setViewportSize(viewport)
        const geometry = await page.locator('.mail-section').evaluate(inbox => {
            const root = document.documentElement
            const rect = inbox.getBoundingClientRect()
            return {
                widthFraction: rect.width / root.clientWidth,
                bottomFraction: rect.bottom / root.clientHeight,
                overflowX: root.scrollWidth - root.clientWidth,
                overflowY: root.scrollHeight - root.clientHeight,
            }
        })
        expect(geometry.widthFraction).toBeGreaterThan(0.85)
        expect(geometry.bottomFraction).toBeGreaterThan(0.9)
        expect(geometry.overflowX).toBe(0)
        expect(geometry.overflowY).toBe(0)
        await expect(page.locator('.mail-status')).toBeInViewport({ ratio: 1 })
    }

    await page.setViewportSize({ width: 390, height: 480 })
    await page.keyboard.press('End')
    await expect(page.locator('.mail-status')).toBeInViewport({ ratio: 1 })
})

test('a larger viewport shows more inbox rows and the remaining rows scroll into view', async ({ page, stack }) => {
    await page.setViewportSize({ width: 1536, height: 736 })
    await openRealtimeMailbox(page, stack.url)
    const address = await page.locator('.address-value').textContent()
    await stack.smtp.sendMail({
        from: 'sender@example.test', to: address, subject: 'Letter with attachment',
        attachments: [{ filename: 'details.txt', content: 'Details' }],
    })
    await expect(page.getByText('Letter with attachment')).toBeVisible({ timeout: 15_000 })
    stack.seedInbox(address, 24, 'Inbox row')
    await page.reload()
    await expectRealtimeMailbox(page)
    const list = page.locator('.letter-list')
    const visibleRows = () => list.evaluate(element => {
        const bounds = element.getBoundingClientRect()
        return [...element.children].filter(row => {
            const rect = row.getBoundingClientRect()
            return rect.top >= bounds.top && rect.bottom <= bounds.bottom
        }).length
    })
    const initialRows = await visibleRows()
    expect(initialRows).toBeGreaterThan(0)
    expect(await page.evaluate(() => document.documentElement.scrollHeight - document.documentElement.clientHeight)).toBe(0)
    await page.setViewportSize({ width: 3072, height: 1472 })
    expect(await visibleRows()).toBeGreaterThan(initialRows)
    const last = list.getByRole('button').last()
    await expect(last).toContainText('Есть вложения')
    await last.scrollIntoViewIfNeeded()
    await expect(last).toBeInViewport()
    expect(await list.evaluate(element => element.scrollTop)).toBeGreaterThan(0)
    expect(await page.evaluate(() => scrollY)).toBe(0)
})

for (const control of ['browser', 'app']) {
    test(`mobile reader returns to the expanded row after delivery using ${control} Back`, async ({ page, stack }) => {
        const address = await seedMailbox(page, stack, 65)
        await page.getByRole('button', { name: 'Показать ещё' }).click()
        const row = letter(page, 23)
        await expect(row).toBeVisible()
        await page.evaluate(() => document.fonts.ready)
        await row.evaluate(element => element.scrollIntoView({ block: 'center' }))
        const before = await row.evaluate(top)
        const historyLength = await page.evaluate(() => history.length)
        const id = (await row.getAttribute('id')).slice('letter-'.length)
        const reads = []
        page.on('request', request => {
            if (new URL(request.url()).pathname === '/api/messages/' + id) reads.push(request)
        })

        await row.evaluate(element => { element.click(); element.click() })
        await expect(page).toHaveURL(stack.url + '/#reader')
        await expect(reader(page)).toHaveText('History letter 23')
        await expect(page.getByText('В письме нет текста.')).toBeVisible()
        expect(await page.evaluate(() => history.length)).toBe(historyLength + 1)
        expect(reads).toHaveLength(1)

        const mail = await stack.smtp.sendMail({ from: 'sender@example.test', to: address, subject: 'Arrival while reading', text: 'New arrival' })
        expect(mail.accepted).toEqual([address])
        await expect(page.locator('.letter-list .subject').first()).toHaveText('Arrival while reading', { timeout: 15_000 })
        if (control === 'browser') await page.goBack()
        else await page.getByRole('button', { name: 'К входящим' }).evaluate(element => { element.click(); element.click() })
        await expect(page).toHaveURL(stack.url + '/')
        await expect(row).toBeFocused()
        await expect.poll(async () => Math.abs(await row.evaluate(top) - before)).toBeLessThanOrEqual(2)
        await page.goForward()
        await expect(page).toHaveURL(stack.url + '/#reader')
        await expect(reader(page)).toHaveText('History letter 23')
        await expect(page.getByText('В письме нет текста.')).toBeVisible()
        if (control === 'app') {
            await page.reload()
            await expect(page).toHaveURL(stack.url + '/')
            await expect(page.getByRole('button', { name: 'Показать ещё' })).toBeVisible()
            await expect(reader(page)).toHaveCount(0)
        }
    })
}

test('mobile reader restores a first-page letter on reload and handles rotation across 600 and 601 px', async ({ page, stack }) => {
    await seedMailbox(page, stack, 3)
    await page.setViewportSize({ width: 601, height: 480 })
    const length = await page.evaluate(() => history.length)
    await letter(page, 3).click()
    await expect(reader(page)).toHaveText('History letter 3')
    await expect(page).toHaveURL(stack.url + '/')
    expect(await page.evaluate(() => history.length)).toBe(length)

    // Start the mobile visit on the list, independent of how an unpaired desktop selection adapts.
    await page.reload()
    await expectRealtimeMailbox(page)
    await page.setViewportSize({ width: 600, height: 480 })
    await letter(page, 2).click()
    await expect(page).toHaveURL(stack.url + '/#reader')
    await page.reload()
    await expect(reader(page)).toHaveText('History letter 2')
    await expect(page.getByText('В письме нет текста.')).toBeVisible()
    await page.setViewportSize({ width: 601, height: 480 })
    await expect(letter(page, 2)).toBeVisible()
    await expect(reader(page)).toHaveText('History letter 2')
    await page.goBack()
    await expect(page).toHaveURL(stack.url + '/')
    await expect(letter(page, 2)).toBeFocused()
    await page.setViewportSize({ width: 600, height: 480 })
    await page.goForward()
    await expect(reader(page)).toHaveText('History letter 2')
    await expect(page.getByRole('button', { name: 'К входящим' })).toBeVisible()

    await page.goto(stack.url + '/help')
    await page.goto(stack.url + '/#reader')
    await expect(page).toHaveURL(stack.url + '/')
    await expect(letter(page, 2)).toBeVisible()
})

test('mobile reader cannot reopen a previous mailbox from Forward', async ({ page, stack }) => {
    const initial = await seedMailbox(page, stack, 2)
    const row = letter(page, 1)
    const id = (await row.getAttribute('id')).slice('letter-'.length)
    await row.click()
    await expect(page).toHaveURL(stack.url + '/#reader')
    await page.goBack()
    await expect(row).toBeFocused()
    await page.getByRole('button', { name: 'Сменить адрес', exact: true }).click()
    await page.getByRole('dialog').getByRole('button', { name: 'Сменить адрес' }).click()
    await expect(page.locator('.address-value')).not.toHaveText(initial)
    await expect(page.getByText('Писем пока нет')).toBeVisible()
    let reads = 0
    page.on('request', request => { if (new URL(request.url()).pathname === '/api/messages/' + id) reads++ })
    await page.goForward()
    await expect(page).toHaveURL(stack.url + '/')
    await expect(page.getByRole('heading', { name: /^Входящие/ })).toBeVisible()
    await expect(reader(page)).toHaveCount(0)
    expect(reads).toBe(0)
})

test('mobile reader returns to the nearest surviving row when a letter is deleted during loading', async ({ page, stack }) => {
    await seedMailbox(page, stack, 4)
    const row = letter(page, 1)
    const id = (await row.getAttribute('id')).slice('letter-'.length)
    const detail = '**/api/messages/' + id
    const pending = Promise.withResolvers()
    await page.route(detail, route => { pending.resolve(route) })
    await row.click()
    await expect(reader(page)).toHaveText('History letter 1')
    const route = await pending.promise
    stack.sql("DELETE FROM messages WHERE id = :'id'::bigint", ['-v', 'id=' + id])
    await route.continue()
    await expect(page).toHaveURL(stack.url + '/')
    await expect(letter(page, 2)).toBeFocused()
    await expect(row).toHaveCount(0)
})

test('mobile reader focuses the inbox heading when the last letter expires during reading', async ({ page, stack }) => {
    await page.clock.install()
    await openRealtimeMailbox(page, stack.url)
    const address = await page.locator('.address-value').textContent()
    stack.seedInbox(address, 1, 'History letter')
    stack.sql("UPDATE messages SET received_at = now() - interval '365 days' + interval '2 minutes' WHERE recipient = :'recipient'",
        ['-v', 'recipient=' + address])
    await page.reload()
    await expectRealtimeMailbox(page)
    await letter(page, 1).click()
    await expect(reader(page)).toHaveText('History letter 1')
    await expect(page.getByText('В письме нет текста.')).toBeVisible()
    await page.clock.fastForward(125_000)
    await expect(page).toHaveURL(stack.url + '/')
    await expect(page.getByRole('heading', { name: /^Входящие/ })).toBeFocused()
    await expect(letter(page, 1)).toHaveCount(0)
    await expect(page.locator('.address-value')).toHaveText(address)
})

test('a rotated reader keeps its letter after a rejected address change and leaves it after a successful one', async ({ page, stack }) => {
    const address = await seedMailbox(page, stack, 3)
    const row = letter(page, 2)
    await row.click()
    await expect(page).toHaveURL(stack.url + '/#reader')
    await expect(reader(page)).toHaveText('History letter 2')
    await page.setViewportSize({ width: 601, height: 480 })
    const open = page.getByRole('button', { name: 'Сменить адрес', exact: true })
    const dialog = page.getByRole('dialog')
    await open.click()
    const domain = dialog.getByLabel('Домен', { exact: true })
    await domain.selectOption({ label: 'Домен 1' })
    const error = 'На выбранном домене выдача остановлена.'
    await page.route('**/api/emails', route => route.fulfill({
        status: 422, json: { errors: { domain: [error] }, options: [{ domain: '42', formats: ['random'] }] },
    }), { times: 1 })
    await dialog.getByRole('button', { name: 'Сменить адрес' }).click()
    await expect(dialog.getByText(error)).toBeVisible()
    await expect(domain).toHaveValue('')
    await expect(domain.locator('option[value="42"]')).toHaveText('Домен 1')
    await dialog.getByRole('button', { name: 'Отмена' }).click()
    await expect(page).toHaveURL(stack.url + '/#reader')
    await expect(reader(page)).toHaveText('History letter 2')

    await open.click()
    const pending = Promise.withResolvers()
    await page.route('**/api/emails', route => { pending.resolve(route) }, { times: 1 })
    await page.getByRole('dialog').getByRole('button', { name: 'Сменить адрес' }).click()
    const route = await pending.promise
    expect(route.request().method()).toBe('POST')
    await expect(page.locator('.address-value')).toHaveText(address)
    await route.continue()

    await expect(page).toHaveURL(stack.url + '/')
    await expect(page.locator('.address-value')).not.toHaveText(address)
    await expect(page.getByText('Писем пока нет')).toBeVisible()
    await expect(row).toHaveCount(0)
    await expect(page.getByRole('heading', { name: /^Входящие/ })).toBeFocused()
})
