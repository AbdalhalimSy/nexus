<?php

namespace App\Services\Email\Imap;

use DirectoryTree\ImapEngine\Connection\ConnectionInterface;
use DirectoryTree\ImapEngine\Connection\Streams\ImapStream;
use DirectoryTree\ImapEngine\Mailbox;

class PinnedMailbox extends Mailbox
{
    public function connect(?ConnectionInterface $connection = null): void
    {
        if ($connection === null && ! $this->connected()) {
            $connection = new PinnedImapConnection(new ImapStream, (string) $this->config('peer_name'));
        }

        parent::connect($connection);
    }
}
