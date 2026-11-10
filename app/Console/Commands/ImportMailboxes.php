<?php

namespace App\Console\Commands;

use App\Services\Email\MailboxImporter;
use App\Services\Email\MailOperationException;
use Illuminate\Console\Command;
use JsonException;

class ImportMailboxes extends Command
{
    protected $signature = 'nexus:import-mailboxes';

    protected $description = 'Create or update IMAP mailboxes from a JSON document on stdin. Passwords are never printed.';

    public function handle(MailboxImporter $importer): int
    {
        $raw = stream_get_contents(STDIN);
        if ($raw === false || trim($raw) === '') {
            $this->error('Pipe a JSON document on stdin. Passwords must not be passed as arguments.');

            return self::FAILURE;
        }
        try {
            $payload = json_decode($raw === false ? '' : $raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->error('Stdin is not valid JSON.');

            return self::FAILURE;
        }
        if (! is_array($payload) || ! isset($payload['accounts']) || ! is_array($payload['accounts'])) {
            $this->error('Expected {"accounts":[...]} .');

            return self::FAILURE;
        }

        try {
            $results = $importer->import($payload['accounts']);
        } catch (MailOperationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $failed = 0;
        foreach ($results as $row) {
            $line = sprintf(
                '%s  %s  imap=%s  smtp=%s',
                $row['email'],
                $row['result'],
                $row['imap'] ? 'ok' : 'FAILED',
                $row['smtp'] ? 'ok' : 'FAILED',
            );
            if ($row['imap'] && $row['smtp']) {
                $this->line($line);
            } else {
                $failed++;
                $this->error($line.($row['error'] ? '  '.$row['error'] : ''));
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
