<?php

return [

    'name' => 'SAYA Nexus',
    'description' => 'Personal AI Connectivity Hub',
    'version' => '1.1.0',

    'mcp' => [
        'path' => 'mcp',
        // Hostnames accepted in the Host/Origin header of MCP requests (DNS rebinding protection).
        'allowed_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('NEXUS_MCP_ALLOWED_HOSTS', 'localhost,127.0.0.1'))))),
        'session_ttl' => (int) env('NEXUS_MCP_SESSION_TTL', 3600),
        'max_body_bytes' => 1024 * 1024,
        'rate_limit_per_minute' => (int) env('NEXUS_MCP_RATE_LIMIT', 120),
    ],

    'mail' => [
        'timeout' => (int) env('NEXUS_MAIL_TIMEOUT', 20),
        // Only honoured outside production. Lets local development reach Mailpit/Dovecot on loopback.
        'allow_private_hosts' => (bool) env('NEXUS_ALLOW_PRIVATE_MAIL_HOSTS', false),
        'imap_ports' => [993, 143],
        'smtp_ports' => [465, 587, 25, 2525],
        // Extra IMAP/SMTP ports for a local test server (e.g. GreenMail on 3143/3025).
        // Only honoured together with allow_private_hosts, so never in production.
        'dev_ports' => array_values(array_filter(array_map('intval', explode(',', (string) env('NEXUS_DEV_MAIL_PORTS', ''))))),
        'max_attachment_bytes' => (int) env('NEXUS_MAX_ATTACHMENT_BYTES', 10 * 1024 * 1024),
        'max_total_outbound_attachment_bytes' => 20 * 1024 * 1024,
        'max_recipients' => 50,
        'max_body_chars' => 200_000,
        'list_max_per_page' => 50,
        'unified_per_account' => 20,
        'thread_max_messages' => 25,
        'mcp_body_max_chars' => 40_000,
    ],

    'approvals' => [
        'expire_hours' => (int) env('NEXUS_APPROVAL_EXPIRE_HOURS', 72),
    ],

    'tokens' => [
        'prefix' => 'nxa_',
    ],

    // OAuth 2.1 sign-in for MCP clients that cannot send a static bearer token (hosted
    // connectors). Off until the owner enables it in Settings. Access tokens are ordinary
    // agent credentials with a short lifetime; refresh tokens rotate on every use.
    'mcp_oauth' => [
        'scope' => 'mcp',
        'access_token_minutes' => (int) env('NEXUS_OAUTH_ACCESS_MINUTES', 60),
        'refresh_token_days' => (int) env('NEXUS_OAUTH_REFRESH_DAYS', 30),
        'code_seconds' => 300,
        'request_minutes' => 15,
        'max_clients' => 500,
    ],

    'oauth' => [
        'google' => [
            'client_id' => env('GOOGLE_CLIENT_ID'),
            'client_secret' => env('GOOGLE_CLIENT_SECRET'),
            'authorize_url' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token_url' => 'https://oauth2.googleapis.com/token',
            'scopes' => ['https://mail.google.com/', 'openid', 'email'],
            'imap' => ['host' => 'imap.gmail.com', 'port' => 993, 'encryption' => 'ssl'],
            'smtp' => ['host' => 'smtp.gmail.com', 'port' => 465, 'encryption' => 'ssl'],
        ],
        'microsoft' => [
            'client_id' => env('MICROSOFT_CLIENT_ID'),
            'client_secret' => env('MICROSOFT_CLIENT_SECRET'),
            'tenant' => env('MICROSOFT_TENANT', 'common'),
            'authorize_url' => 'https://login.microsoftonline.com/{tenant}/oauth2/v2.0/authorize',
            'token_url' => 'https://login.microsoftonline.com/{tenant}/oauth2/v2.0/token',
            'scopes' => [
                'offline_access',
                'openid',
                'email',
                'https://outlook.office.com/IMAP.AccessAsUser.All',
                'https://outlook.office.com/SMTP.Send',
            ],
            'imap' => ['host' => 'outlook.office365.com', 'port' => 993, 'encryption' => 'ssl'],
            'smtp' => ['host' => 'smtp.office365.com', 'port' => 587, 'encryption' => 'starttls'],
        ],
    ],
];
