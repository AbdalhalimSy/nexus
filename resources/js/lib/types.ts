export type Health = 'ok' | 'error' | 'unknown';

export interface Restrictions {
    read_only: boolean;
    disable_sending: boolean;
    save_to_sent: boolean;
}

export interface Account {
    id: string;
    name: string;
    email_address: string;
    from_name: string | null;
    provider: 'imap' | 'gmail' | 'microsoft';
    auth_type: 'password' | 'oauth';
    status: 'active' | 'disabled' | 'disconnected' | string;
    has_credentials: boolean;
    imap_health: Health;
    smtp_health: Health;
    imap_checked_at: string | null;
    smtp_checked_at: string | null;
    last_error: string | null;
    capabilities: Record<string, boolean | string>;
    restrictions: Restrictions;
    agents_count?: number;
}

export interface AccountDetail extends Account {
    imap_host: string | null;
    imap_port: number | null;
    imap_encryption: string | null;
    smtp_host: string | null;
    smtp_port: number | null;
    smtp_encryption: string | null;
    username: string | null;
    smtp_username: string | null;
    has_password: boolean;
    has_smtp_password: boolean;
    sent_folder: string | null;
    drafts_folder: string | null;
    created_at: string | null;
    agents?: { id: string; name: string; status: string; abilities: string[] }[];
}

export interface Provider {
    key: string;
    label: string;
    configured: boolean;
    oauth: boolean;
    capabilities: Record<string, boolean | string>;
}

export interface MailAddress {
    email: string;
    name: string | null;
}

export interface MessageSummary {
    uid: number;
    folder: string;
    message_id: string | null;
    subject: string;
    from: MailAddress | null;
    to: MailAddress[];
    date: string | null;
    seen: boolean;
    flagged: boolean;
    answered: boolean;
    draft: boolean;
    size: number | null;
    has_attachments: boolean | null;
    account_id?: string;
    account_name?: string;
    account_email?: string;
}

export interface Attachment {
    index: number;
    filename: string;
    content_type: string;
    size: number | null;
    inline: boolean;
}

export interface EmailThread {
    folder: string;
    root_uid: number;
    messages: MessageSummary[];
    note: string;
}

export interface MessageDetail extends MessageSummary {
    cc: MailAddress[];
    bcc: MailAddress[];
    reply_to: MailAddress | null;
    in_reply_to: string | null;
    references: string | null;
    text: string | null;
    html: string | null;
    attachments: Attachment[];
    has_remote_images: boolean;
    remote_images_loaded: boolean;
}

export interface Folder {
    path: string;
    name: string;
    delimiter: string | null;
    special_use: string | null;
    selectable: boolean;
}

export interface AuditEntry {
    id: number;
    actor_type: 'owner' | 'agent' | 'system';
    agent: { id: string | null; name: string } | null;
    account: string | null;
    category: string;
    action: string;
    outcome: 'success' | 'denied' | 'failed';
    severity: 'info' | 'warning' | 'critical';
    ip_address: string | null;
    context: Record<string, unknown> | null;
    created_at: string;
}

export interface Agent {
    id: string;
    name: string;
    description: string | null;
    client_type: string | null;
    status: 'active' | 'suspended' | 'revoked';
    last_used_at: string | null;
    last_ip: string | null;
    last_client: string | null;
    created_at: string | null;
    accounts_count?: number;
    active_tokens_count?: number;
}

export const ABILITIES = [
    'can_read',
    'can_search',
    'can_read_attachments',
    'can_draft',
    'can_request_send',
    'can_execute_approved_send',
    'can_mark',
    'can_move',
] as const;
export type Ability = (typeof ABILITIES)[number];

export type Permission = { account_id: string; allowed_folders: string[] | null; account_name?: string; account_email?: string } & Record<Ability, boolean>;

export interface AgentToken {
    id: number;
    name: string;
    prefix: string;
    expires_at: string | null;
    last_used_at: string | null;
    revoked_at: string | null;
    valid: boolean;
    created_at: string | null;
}

export interface AgentDetail extends Agent {
    tokens: AgentToken[];
    permissions: Permission[];
    recent_activity: AuditEntry[];
    mcp_url: string;
}

export type SendStatus = 'pending' | 'approved' | 'rejected' | 'cancelled' | 'expired' | 'sending' | 'sent' | 'failed' | 'uncertain';

export interface SendRequestRow {
    request_id: string;
    status: SendStatus;
    source: 'agent' | 'owner';
    account_id: string | null;
    summary: string;
    created_at: string | null;
    expires_at: string | null;
    approved_at: string | null;
    rejected_at: string | null;
    sent_at: string | null;
    attempt_count: number;
    last_error: string | null;
    decision_note: string | null;
    next_step: string;
    agent: { id: string; name: string } | null;
    account: { id: string; email: string; name: string } | null;
    recipients_count: number;
    attachments_count: number;
}

export interface SendRequestDetail extends SendRequestRow {
    payload_hash: string;
    approved_payload_hash: string | null;
    approver: string | null;
    message: {
        from: MailAddress;
        to: MailAddress[];
        cc: MailAddress[];
        bcc: MailAddress[];
        subject: string;
        text: string;
        html: string | null;
        in_reply_to: string | null;
        message_id: string;
        attachments: { filename: string; content_type: string; size: number; sha256?: string; source?: string }[];
        context: { mode?: string; source_folder?: string; source_uid?: number } | null;
    };
    attempts: {
        number: number;
        triggered_by: string;
        outcome: string;
        error: string | null;
        smtp_response: string | null;
        started_at: string | null;
        finished_at: string | null;
    }[];
}

export interface Draft {
    draft_id: string;
    account_id: string;
    account_email: string;
    created_by: 'agent' | 'owner';
    agent_name: string | null;
    to: MailAddress[];
    cc: MailAddress[];
    bcc: MailAddress[];
    subject: string | null;
    body_text: string | null;
    body_html: string | null;
    reference: { mode: string; folder: string; uid: number; include_attachments?: boolean } | null;
    updated_at: string | null;
    created_at: string | null;
}

export interface Paginated<T> {
    data: T[];
    meta: { page: number; last_page: number; total: number };
}

export interface Me {
    authenticated: boolean;
    two_factor_pending: boolean;
    user: { name: string; email: string; two_factor_enabled: boolean; last_login_at: string | null } | null;
    app: { name: string; version: string; mcp_url: string };
}
