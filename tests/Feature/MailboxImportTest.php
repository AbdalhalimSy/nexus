<?php

namespace Tests\Feature;

use App\Models\EmailAccount;
use App\Services\Email\MailboxImporter;
use App\Services\Email\MailReader;
use App\Services\Email\SmtpSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MailboxImportTest extends TestCase
{
    use RefreshDatabase;

    private function row(string $email = 'info@example.com', string $password = 'mailbox-secret-xyz'): array
    {
        return [
            'name' => 'Example — Info',
            'email' => $email,
            'from_name' => 'Example',
            'username' => $email,
            'password' => $password,
            'imap_host' => 'mail.example.com',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'smtp_host' => 'mail.example.com',
            'smtp_port' => 465,
            'smtp_encryption' => 'ssl',
        ];
    }

    public function test_import_encrypts_the_password_and_never_returns_it(): void
    {
        $this->mock(MailReader::class, function ($mock) {
            $mock->shouldReceive('testConnection')->once()->andReturn([
                'capabilities' => ['IMAP4rev1', 'MOVE', 'UIDPLUS'],
                'folders' => [
                    ['path' => 'Sent', 'special_use' => 'sent'],
                    ['path' => 'Drafts', 'special_use' => 'drafts'],
                ],
                'inbox_messages' => 3,
                'inbox_unseen' => 1,
            ]);
        });
        $this->mock(SmtpSender::class, fn ($mock) => $mock->shouldReceive('test')->once()->andReturn(['ok' => true]));

        $result = app(MailboxImporter::class)->import([$this->row()])[0];

        $this->assertSame('created', $result['result']);
        $this->assertTrue($result['imap']);
        $this->assertTrue($result['smtp']);
        $this->assertStringNotContainsString('mailbox-secret-xyz', json_encode($result));

        $account = EmailAccount::query()->where('email_address', 'info@example.com')->firstOrFail();
        $this->assertSame('mailbox-secret-xyz', $account->credentials['password']);
        $this->assertSame('Sent', $account->sent_folder);
        $stored = (string) DB::table('email_accounts')->where('id', $account->id)->value('credentials');
        $this->assertStringNotContainsString('mailbox-secret-xyz', $stored);
    }

    public function test_a_second_import_updates_the_same_mailbox(): void
    {
        $this->mock(MailReader::class, fn ($mock) => $mock->shouldReceive('testConnection')->twice()->andReturn([
            'capabilities' => [],
            'folders' => [],
            'inbox_messages' => 0,
            'inbox_unseen' => 0,
        ]));
        $this->mock(SmtpSender::class, fn ($mock) => $mock->shouldReceive('test')->twice()->andReturn(['ok' => true]));

        $importer = app(MailboxImporter::class);
        $importer->import([$this->row(password: 'first-password-1')]);
        $again = $importer->import([$this->row(password: 'second-password-2')])[0];

        $this->assertSame('updated', $again['result']);
        $this->assertSame(1, EmailAccount::query()->count());
        $this->assertSame('second-password-2', EmailAccount::query()->first()->credentials['password']);
    }

    public function test_command_refuses_empty_stdin(): void
    {
        $this->artisan('nexus:import-mailboxes')
            ->expectsOutputToContain('Pipe a JSON document')
            ->assertExitCode(1);
    }
}
