import { localized } from '../locale.ts'

const messages = localized({
    ru: {
        paused: 'Выдача временных адресов приостановлена.',
        quota: 'Лимит выдачи адресов исчерпан. Повторите позже.',
        noDomains: 'Нет доступных доменов для выдачи адреса.',
        missing: 'Письмо больше недоступно.',
        rateLimit: 'Слишком много запросов. Повторите позже.',
        reset: 'Список писем изменился. Обновите входящие.',
        changed: 'В другой вкладке уже выбран новый адрес.',
        exhausted: 'Не удалось подобрать свободное имя. Попробуйте ещё раз или выберите другой формат.',
        session: 'Сессия изменилась. Перезагрузите страницу.',
        choice: 'Проверьте доступные домены и форматы.',
        domain: 'Этот домен недоступен для выдачи.',
        format: 'Выберите один из доступных форматов имени.',
        service: 'Сервис временно недоступен. Попробуйте ещё раз.',
        network: 'Не удалось связаться с сервером. Проверьте соединение.',
        reload: 'Адрес изменился. Проверьте почту ещё раз.',
        access_revoked: 'Сессия завершена. Войдите снова для доступа к своему ящику.',
        rate_limited: 'Почту недавно проверяли. Повторите чуть позже.',
        timeout: 'Сервер не подтвердил проверку почты. Повторите позже.',
        unavailable: 'Не удалось проверить почту. Восстанавливаем соединение.',
        busy: 'Сервис занят. Повторите чуть позже.',
        invalid_request: 'Сервер не смог обработать проверку почты.',
    },
    en: {
        paused: 'New temporary addresses are paused.',
        quota: 'You’ve reached the address limit. Try again later.',
        noDomains: 'No domains are available for new addresses.',
        missing: 'This message is no longer available.',
        rateLimit: 'Too many requests. Try again later.',
        reset: 'The message list has changed. Refresh your inbox.',
        changed: 'A new address was selected in another tab.',
        exhausted: 'No free name found. Try again or choose a different format.',
        session: 'Your session has changed. Reload this page.',
        choice: 'Check the available domains and name formats.',
        domain: 'This domain is unavailable. Choose another one.',
        format: 'Choose an available name format.',
        service: 'The service is temporarily unavailable. Try again.',
        network: 'Could not reach the server. Check your connection.',
        reload: 'Your address has changed. Check your mail again.',
        access_revoked: 'Your session has ended. Sign in again to access your mailbox.',
        rate_limited: 'Mail was checked recently. Try again shortly.',
        timeout: 'The server did not confirm the mail check. Try again later.',
        unavailable: 'Could not check mail. Reconnecting.',
        busy: 'The service is busy. Try again shortly.',
        invalid_request: 'The server could not process the mail check.',
    },
})

type ErrorKey = keyof typeof messages.value

export class MailboxError extends Error {
    private readonly key: ErrorKey

    constructor(key: ErrorKey) {
        super()
        this.key = key
    }

    get message() {
        return messages.value[this.key]
    }
}
