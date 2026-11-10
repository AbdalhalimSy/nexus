<?php

namespace App\Services\MCP\Tools;

use App\Models\Agent;
use App\Services\Email\MailReader;
use App\Services\MCP\McpTool;
use App\Services\Permissions\AccessGuard;
use Mcp\Schema\ToolAnnotations;

class SearchEmails extends McpTool
{
    public function __construct(private readonly AccessGuard $guard, private readonly MailReader $reader) {}

    public function name(): string
    {
        return 'search_emails';
    }

    public function title(): string
    {
        return 'Search emails';
    }

    public function description(): string
    {
        return 'Server-side IMAP search within one folder of an authorized account. All criteria are combined with AND. Dates are YYYY-MM-DD. Non-ASCII search terms depend on server support.';
    }

    protected function properties(): array
    {
        $text = ['type' => 'string', 'maxLength' => 200];

        return [
            'account_id' => self::accountIdProp(),
            'folder' => self::folderProp(),
            'query' => $text + ['description' => 'Full-text match on headers and body.'],
            'from' => $text,
            'to' => $text,
            'subject' => $text,
            'body' => $text,
            'since' => ['type' => 'string', 'format' => 'date'],
            'before' => ['type' => 'string', 'format' => 'date'],
            'unread_only' => ['type' => 'boolean', 'default' => false],
            'flagged_only' => ['type' => 'boolean', 'default' => false],
            'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
            'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20],
        ];
    }

    protected function required(): array
    {
        return ['account_id'];
    }

    public function annotations(): ToolAnnotations
    {
        return self::readOnly($this->title());
    }

    public function handle(array $args, Agent $agent): array
    {
        $folder = MailReader::validateFolder((string) ($args['folder'] ?? 'INBOX'));
        [$account] = $this->guard->authorize($agent, $args['account_id'] ?? null, 'can_search', $folder);

        $criteria = array_intersect_key($args, array_flip(['query', 'from', 'to', 'subject', 'body', 'since', 'before']));
        $criteria['unseen'] = (bool) ($args['unread_only'] ?? false);
        $criteria['flagged'] = (bool) ($args['flagged_only'] ?? false);

        $result = $this->reader->search($account, $folder, $criteria, (int) ($args['page'] ?? 1), (int) ($args['per_page'] ?? 20));

        return ['account_id' => $account->uuid, 'security_notice' => self::UNTRUSTED_NOTICE] + $result;
    }
}
