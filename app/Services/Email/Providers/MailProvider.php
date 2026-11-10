<?php

namespace App\Services\Email\Providers;

use App\Models\EmailAccount;
use App\Services\Email\ConnectionSettings;

interface MailProvider
{
    public function key(): string;

    public function label(): string;

    /** Whether the provider can be used with the current server configuration. */
    public function isConfigured(): bool;

    public function imapSettings(EmailAccount $account): ConnectionSettings;

    public function smtpSettings(EmailAccount $account): ConnectionSettings;

    /** @return array<string, bool> */
    public function capabilities(): array;
}
