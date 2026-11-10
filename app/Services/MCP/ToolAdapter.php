<?php

namespace App\Services\MCP;

use App\Security\AuditLogger;
use App\Services\Approvals\SendWorkflowException;
use App\Services\Email\MailOperationException;
use App\Services\Permissions\AccessDeniedException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\Content\Content;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\ClientGateway;
use Mcp\Server\Handler\ToolHandlerInterface;
use Throwable;

/**
 * Bridges an McpTool to the SDK: injects the authenticated agent, maps domain
 * failures to MCP tool errors (isError results), and writes the audit trail.
 */
class ToolAdapter implements ToolHandlerInterface
{
    public function __construct(
        private readonly McpTool $tool,
        private readonly AgentContext $context,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(array $arguments, ClientGateway $gateway): mixed
    {
        $args = array_filter($arguments, fn ($key) => ! str_starts_with((string) $key, '_'), ARRAY_FILTER_USE_KEY);
        $agent = $this->context->agent();
        $auditContext = $this->tool->auditContext($args);

        try {
            $result = $this->tool->handle($args, $agent);
        } catch (AccessDeniedException|MailOperationException|SendWorkflowException $e) {
            $this->audit->agent($agent, 'mail', 'tool:'.$this->tool->name(), $e instanceof AccessDeniedException ? 'denied' : 'failed', $auditContext + ['error' => $e->getMessage()]);
            throw new ToolCallException($e->getMessage());
        } catch (ModelNotFoundException) {
            $this->audit->agent($agent, 'mail', 'tool:'.$this->tool->name(), 'failed', $auditContext + ['error' => 'not_found']);
            throw new ToolCallException('Requested item not found or not accessible to this agent.');
        } catch (\InvalidArgumentException $e) {
            throw new ToolCallException('Invalid arguments: '.$e->getMessage());
        } catch (Throwable $e) {
            report($e);
            $this->audit->agent($agent, 'mail', 'tool:'.$this->tool->name(), 'failed', $auditContext + ['error' => 'internal_error']);
            throw new ToolCallException('Internal error while executing the tool.');
        }

        $this->audit->agent($agent, 'mail', 'tool:'.$this->tool->name(), 'success', $auditContext);

        if ($result !== [] && array_is_list($result) && $result[0] instanceof Content) {
            return new CallToolResult($result);
        }

        return $result;
    }
}
