export interface Mailbox {
    id: number
    email: string
    expires_at: string | null
    search_enabled?: boolean
    can_manage_trash?: boolean
}

export type MailFolder = 'inbox' | 'trash'

export type AddressFormat = 'random' | 'words'

export interface MailboxDomainOption {
    /** The public picker receives a string ID. Only the panel receives a domain name. */
    domain: string
    formats: AddressFormat[]
}

export interface AddressChoice {
    domain?: string
    format?: AddressFormat
}

export interface Attachment {
    filename: string
    url: string
    mime: string | null
    size: number | null
}

interface MessageHeader {
    id: number
    from: string | null
    subject: string | null
    received_at: string
    expires_at: string | null
}

export interface MessageSummary extends MessageHeader {
    has_attachments: boolean
}

export interface MessagePage {
    data: MessageSummary[]
    meta: { next_cursor: string | null, delta?: boolean, reset_revision?: number }
}

export interface EmailMessage extends MessageHeader {
    folder?: MailFolder
    can_manage_trash?: boolean
    reset_revision?: number
    body_text: string | null
    alternative_text?: string | null
    html_preview: string | null
    attachments: Attachment[]
    forwarding?: ForwardAvailability
}

export interface ForwardAvailability {
    available: boolean
    reason: 'mode_disabled' | 'blocked_by_filter' | 'ingress_unavailable' | 'untrusted_authentication_results' | null
    content: 'original' | 'archive'
}
