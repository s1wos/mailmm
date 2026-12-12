import { randomBytes, randomUUID } from 'node:crypto'
import { expect } from '@playwright/test'
import { login, openRealtimeMailbox, test } from './stack.mjs'

test.use({
    forwardingEnabled: true,
    channel: process.env.PLAYWRIGHT_CHANNEL || undefined,
    launchOptions: { ignoreDefaultArgs: ['--hide-scrollbars'] },
})

const phoneViewports = [[320, 740], [390, 844], [844, 390], [390, 844]]

async function expectFormFits(form) {
    const layout = await form.evaluate(element => {
        const parent = element.parentElement
        const style = getComputedStyle(parent)
        const bounds = element.getBoundingClientRect()
        const left = parent.getBoundingClientRect().left + parent.clientLeft + parseFloat(style.paddingLeft)
        const right = left + parent.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight)
        const controls = [...element.querySelectorAll('input:not([type="hidden"]), button')]
        return {
            leftGap: Math.abs(bounds.left - left),
            rightGap: Math.abs(bounds.right - right),
            clipped: controls.filter(control => {
                const rect = control.getBoundingClientRect()
                return rect.left < bounds.left - 1 || rect.right > bounds.right + 1
            }).map(control => control.name || control.textContent.trim()),
            overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        }
    })
    expect(layout.leftGap).toBeLessThanOrEqual(1)
    expect(layout.rightGap).toBeLessThanOrEqual(1)
    expect(layout.clipped).toEqual([])
    expect(layout.overflow).toBeLessThanOrEqual(0)
}

test('Postfix delivers a signed DSN to the dedicated return domain outside the mailbox archive', async ({ stack, tlsSmtp }) => {
    const id = randomUUID()
    const vars = ['-Atq', '-v', 'id=' + id]
    stack.sql(`WITH original AS (
        INSERT INTO messages (recipient, "from", subject, received_at)
        VALUES ('owner@mailmm.test', 'author@outside.test', 'Forwarded message', now()) RETURNING id
    ) INSERT INTO mail_forwards (id, message_id, mode, destination, status, created_at, updated_at)
        SELECT :'id', id, 'manual', 'reader@outside.test', 'accepted', now(), now() FROM original`, vars)
    const to = stack.compose(['exec', '-T', '-u', 'www-data', 'app', 'php', '-r',
        `require 'vendor/autoload.php';
         $app = require 'bootstrap/app.php';
         $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
         echo App\\Services\\ForwardingFeedback::address($argv[1]);`, '--', id]).trim()
    expect(to).toMatch(/@bounce\.test$/)
    const raw = [
        'From: mailer-daemon@outside.test', 'To: ' + to, 'MIME-Version: 1.0',
        'Content-Type: multipart/report; report-type=delivery-status; boundary=q', '',
        '--q', 'Content-Type: text/plain', '', 'Failed',
        '--q', 'Content-Type: message/delivery-status', '', 'Reporting-MTA: dns; mx.outside.test', '',
        'Final-Recipient: rfc822; reader@outside.test', 'Action: failed', 'Status: 5.1.1', '', '--q--', '',
    ].join('\r\n')
    const report = await tlsSmtp.sendMail({ envelope: { from: '', to }, raw })
    expect(report.accepted).toEqual([to])
    await expect.poll(() => stack.sql("SELECT error_code FROM mail_forwards WHERE id = :'id' AND status = 'bounced'", vars).trim(),
        { timeout: 15_000 }).toBe('permanent_bounce')
    expect(stack.sql("SELECT count(*) FROM messages WHERE recipient LIKE '%@bounce.test'", ['-At']).trim()).toBe('0')
})

test('a verified rule and a manual share deliver the original HTML and files to one chosen recipient', async ({ page, browser, stack }) => {
    test.setTimeout(160_000)
    await login(page, stack.url, stack.admin)
    await page.goto(stack.url + '/admin/mailboxes')
    await page.getByLabel('Имя до @').fill('forward-owner'.padEnd(64, 'x'))
    await page.getByRole('button', { name: 'Создать ящик' }).click()
    const credentials = page.locator('.credentials code')
    await expect(credentials).toHaveCount(2)
    const [email, password] = await credentials.allTextContents()
    const context = await browser.newContext()
    try {
        const owner = await context.newPage()
        await login(owner, stack.url, { email, password })
        await openRealtimeMailbox(owner, stack.url)
        await owner.getByRole('link', { name: 'Автопересылка' }).click()
        await expect(owner).toHaveURL(stack.url + '/admin#auto-forwarding')
        const rule = owner.getByRole('region', { name: 'Автопересылка' })
        await expect.poll(() => rule.evaluate(section => section.contains(document.activeElement))).toBe(true)
        const automatic = 'a'.repeat(64) + '@reader.test'
        const manual = 'm'.repeat(64) + '@reader.test'
        const otherTab = await context.newPage()
        await otherTab.goto(stack.url + '/admin#auto-forwarding')
        const oldRule = otherTab.getByRole('region', { name: 'Автопересылка' })
        await oldRule.getByRole('button', { name: 'Настроить' }).click()
        await oldRule.getByLabel('Адрес назначения').fill(automatic)
        await oldRule.getByLabel('Текущий пароль').fill(password)
        await owner.locator('.owner-password summary').click()
        await rule.getByRole('button', { name: 'Настроить' }).click()
        const destination = rule.getByLabel('Адрес назначения')
        await destination.fill(automatic)
        for (const [width, height] of phoneViewports) {
            await owner.setViewportSize({ width, height })
            await expect(destination).toBeFocused()
            await expect(destination).toHaveValue(automatic)
            await expectFormFits(rule.locator('form.stack-form'))
            await expectFormFits(owner.locator('.owner-password form'))
        }
        await rule.getByLabel('Текущий пароль').fill(password)
        await rule.getByRole('button', { name: 'Получить код' }).click()
        await expect(rule.getByLabel('Код из письма')).toBeFocused()
        await expect.poll(() => stack.captures('manual').length, { timeout: 20_000 }).toBe(1)
        const [verification] = stack.captures('manual')
        expect(verification).toMatchObject({ envelope_to: [automatic], from: 'service@out.test' })
        const code = verification.text.match(/\b\d{6}\b/)?.[0]
        expect(code).toBeTruthy()
        await rule.getByLabel('Код из письма').fill(code)
        await rule.getByRole('button', { name: 'Подтвердить' }).click()
        await expect(rule.getByText('Включена', { exact: true })).toBeVisible()
        await oldRule.getByRole('button', { name: 'Получить код' }).click()
        await expect(oldRule.getByRole('alert')).toContainText('Настройка пересылки изменилась')
        await oldRule.getByRole('button', { name: 'Обновить правило' }).click()
        await expect(oldRule.getByText('Включена', { exact: true })).toBeVisible()
        await otherTab.close()
        // The Postfix receipt time has one-second precision. Enter the first full second after activation.
        await expect.poll(() => stack.sql("SELECT date_trunc('second', clock_timestamp()) > activated_at FROM mailbox_forwarding_rules WHERE destination = :'destination'",
            ['-At', '-v', 'destination=' + automatic]).trim()).toBe('t')

        await openRealtimeMailbox(owner, stack.url)
        const html = '<p>Receipt <img src="cid:logo@shop.test"></p>'
        const pdf = Buffer.from([0x25, 0x50, 0x44, 0x46, 0, 0xfe, 0xff, 13, 10])
        const logo = Buffer.from([0x89, 0x50, 0x4e, 0x47, 0, 0xff])
        const subject = 'Invoice for forwarding'
        const accepted = await stack.smtp.sendMail({ envelope: { from: 'store@shop.test', to: email },
            from: 'Store <store@shop.test>', to: 'visible@shop.test', cc: 'copy@shop.test', replyTo: 'replies@shop.test',
            subject, messageId: '<invoice-17@shop.test>', text: 'Receipt', html, attachments: [
                { filename: 'receipt.pdf', content: pdf, contentType: 'application/pdf' },
                { filename: 'logo.png', cid: 'logo@shop.test', content: logo, contentType: 'image/png' },
            ] })
        expect(accepted.accepted).toEqual([email])
        await owner.locator('.letter-preview').filter({ hasText: subject }).click()
        await owner.getByRole('link', { name: 'Переслать' }).click()
        await expect(owner.getByLabel('Кому')).toBeFocused()
        await expect(owner.getByLabel('Кому')).toHaveCSS('outline-style', 'none')
        await owner.getByLabel('Кому').fill(manual)
        for (const [width, height] of phoneViewports) {
            await owner.setViewportSize({ width, height })
            await expect(owner.getByLabel('Кому')).toBeFocused()
            await expect(owner.getByLabel('Кому')).toHaveValue(manual)
            await expectFormFits(owner.locator('.message-forward form'))
        }
        await owner.getByRole('button', { name: 'Отправить' }).click()
        await expect.poll(() => stack.captures('auto').length, { timeout: 25_000 }).toBe(2)
        const copies = stack.captures('auto')
        expect(stack.captures('manual')).toHaveLength(1)
        for (const destination of [automatic, manual]) {
            const received = copies.find(mail => mail.envelope_to.includes(destination))
            expect(received).toMatchObject({ envelope_to: [destination], from: 'store@shop.test', to: 'visible@shop.test',
                cc: 'copy@shop.test', reply_to: 'replies@shop.test', subject, message_id: 'invoice-17@shop.test' })
            expect(received.html.trim()).toBe(html)
            expect(received.text.trim()).toBe('Receipt')
            expect(received.files).toEqual({
                'receipt.pdf': { bytes: pdf.toString('base64'), cid: '' },
                'logo.png': { bytes: logo.toString('base64'), cid: 'logo@shop.test' },
            })
        }
        const status = owner.getByRole('listitem').filter({ hasText: manual })
        await expect(status).toContainText('Передано почтовому серверу', { timeout: 12_000 })
        await owner.reload()
        await expect(status).toContainText('Передано почтовому серверу')
    } finally {
        await context.close()
    }
})

test('a message archived before originals were saved can be forwarded with its text and attachment', async ({ page, stack }) => {
    const subject = 'Archived invoice'
    const recipient = 'historical@mailmm.test'
    const destination = 'archived-invoice@reader.test'
    const bytes = Buffer.from([0xff, 0, 0x42, 10])
    const key = 'ab'.repeat(32)
    const path = 'mail/ab/' + key + '-0'
    const files = [{ filename: 'invoice.bin', path, mime: 'application/octet-stream', size: bytes.length }]
    stack.compose(['exec', '-T', 'app', 'php', '-r',
        '$path = "storage/app/private/".$argv[1]; if (!is_dir(dirname($path))) mkdir(dirname($path), 0775, true);'
        + ' exit(file_put_contents($path, base64_decode($argv[2])) === false ? 1 : 0);', '--', path, bytes.toString('base64')])
    stack.sql(`INSERT INTO messages (recipient, delivery_key, "from", subject, body_text, attachments, received_at)
        VALUES (:'recipient', :'key', 'shop@archive.test', :'subject', 'Saved invoice text', :'files'::json, now())`,
        ['-v', 'recipient=' + recipient, '-v', 'key=' + key, '-v', 'subject=' + subject, '-v', 'files=' + JSON.stringify(files)])

    await login(page, stack.url, stack.admin)
    await page.goto(stack.url + '/admin/archive?delivery=all')
    await page.getByRole('link', { name: new RegExp(subject) }).click()
    await page.getByRole('button', { name: 'Переслать' }).click()
    await expect(page.getByText(/текст письма и сохранённые вложения/)).toBeVisible()
    await page.getByLabel('Кому').fill(destination)
    await page.getByRole('button', { name: 'Отправить' }).click()
    const captures = () => stack.captures('manual').filter(mail => mail.envelope_to.includes(destination))
    await expect.poll(() => captures().length, { timeout: 25_000 }).toBe(1)
    const [mail] = captures()
    expect(mail).toMatchObject({ envelope_to: [destination], from: 'service@out.test', to: destination, reply_to: 'shop@archive.test', subject })
    expect(mail.text).toContain('shop@archive.test')
    expect(mail.text).toContain('Saved invoice text')
    expect(mail.files).toEqual({ 'invoice.bin': { bytes: bytes.toString('base64'), cid: '' } })
})

test('PostgreSQL admits only one of two users competing for the last hourly forwarding slot', async ({ page, browser, stack }) => {
    test.setTimeout(90_000)
    const other = { email: 'quota-admin@e2e.test', password: randomBytes(24).toString('hex') }
    stack.compose(['exec', '-T', 'app', 'php', 'artisan', 'mail:admin', other.email], {
        input: other.password + '\n' + other.password + '\n',
    })
    const context = await browser.newContext()
    try {
        const otherPage = await context.newPage()
        await login(page, stack.url, stack.admin)
        await login(otherPage, stack.url, other)
        const token = async actor => {
            const cookie = (await actor.context().cookies(stack.url)).find(item => item.name === 'XSRF-TOKEN')
            expect(cookie).toBeDefined()
            return decodeURIComponent(cookie.value)
        }
        const tokens = await Promise.all([token(page), token(otherPage)])
        const sql = query => stack.sql(query, ['-Atq']).trim()
        const letters = sql(`INSERT INTO messages (recipient, "from", subject, received_at) VALUES
            ('first@mailmm.test', 'author@archive.test', 'First quota letter', now()),
            ('second@mailmm.test', 'author@archive.test', 'Second quota letter', now()) RETURNING id`).split(/\r?\n/)
        const limit = Number(stack.compose(['exec', '-T', 'app', 'printenv', 'FORWARD_TOTAL']))
        expect(limit).toBeGreaterThan(1)
        const marker = 'forward-quota-' + randomUUID()
        const holder = `SELECT pid FROM pg_stat_activity WHERE application_name = '${marker}'`
        const send = (actor, index) => actor.request.post(`${stack.url}/admin/messages/${letters[index]}/forwards`, {
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': tokens[index] },
            data: { to: `quota-${index}@reader.test`, request_id: randomUUID() },
            timeout: 25_000,
        })

        stack.compose(['pause', 'forward-worker'])
        try {
            // Keep the whole contention test in one UTC quota window.
            await expect.poll(() => sql("SELECT date_trunc('hour', now()) + interval '1 hour' > now() + interval '20 seconds'"),
                { timeout: 25_000 }).toBe('t')
            const hour = sql("SELECT extract(epoch FROM date_trunc('hour', now()))::bigint")
            sql(`INSERT INTO forwarding_quota_buckets (hour, scope, used) VALUES (${hour}, 'total', ${limit - 1})
                ON CONFLICT (hour, scope) DO UPDATE SET used = excluded.used`)

            let requests, contentionError
            try {
                stack.compose(['exec', '-d', '-T', '-e', 'PGAPPNAME=' + marker, 'db', 'psql', '-U', 'postgres', '-d', 'mailmm',
                    '-v', 'ON_ERROR_STOP=1', '-c', `BEGIN; SELECT 1 FROM forwarding_quota_buckets
                        WHERE hour = ${hour} AND scope = 'total' FOR UPDATE; SELECT pg_sleep(40); ROLLBACK;`])
                await expect.poll(() => sql(`SELECT EXISTS (SELECT FROM pg_stat_activity WHERE pid IN (${holder}) AND wait_event = 'PgSleep')`)).toBe('t')
                requests = Promise.allSettled([send(page, 0), send(otherPage, 1)])
                await expect.poll(() => sql(`SELECT count(*) FROM pg_stat_activity WHERE wait_event_type = 'Lock'
                    AND query LIKE '%forwarding_quota_buckets%' AND pid NOT IN (${holder})`), { timeout: 12_000 })
                    .toBe('2').catch(error => { contentionError = error })
            } finally {
                sql(`SELECT pg_terminate_backend(pid) FROM (${holder}) AS holder`)
                await requests
            }

            const responses = (await requests).map(result => {
                if (result.status === 'rejected') throw result.reason
                return result.value
            })
            expect(responses.map(response => response.status()).sort()).toEqual([202, 429])
            if (contentionError) throw contentionError
            const accepted = await responses.find(response => response.status() === 202).json()
            const rejected = responses.find(response => response.status() === 429)
            expect(await rejected.json()).toMatchObject({ code: 'quota_exceeded' })
            expect(accepted.forward.status).toBe('queued')
            expect(sql(`SELECT count(*) FROM mail_forwards WHERE message_id IN (${letters.join(',')}) AND status = 'queued'`)).toBe('1')
            expect(sql(`SELECT count(*) FROM jobs WHERE queue = 'forwarding'
                AND payload::jsonb->>'displayName' = 'App\\Jobs\\SendMailForward:${accepted.forward.id}'`)).toBe('1')
            expect(sql(`SELECT used FROM forwarding_quota_buckets WHERE hour = ${hour} AND scope = 'total'`)).toBe(String(limit))
        } finally {
            stack.compose(['unpause', 'forward-worker'])
        }
    } finally {
        await context.close()
    }
})
