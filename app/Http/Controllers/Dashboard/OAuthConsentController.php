<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Services\Agents\AgentService;
use App\Services\OAuth\McpOAuthServer;
use App\Services\OAuth\OAuthError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Consent screen API: the owner decides whether an MCP client may connect, and as which agent. */
class OAuthConsentController extends Controller
{
    public function __construct(private readonly McpOAuthServer $server, private readonly AgentService $agents) {}

    public function show(string $id): JsonResponse
    {
        $request = $this->server->parked($id);
        if (! $request) {
            return response()->json(['message' => 'This sign-in request has expired. Start again from your AI client.'], 404);
        }
        $client = $request['client'];

        return response()->json(['data' => [
            'client' => [
                'name' => $client->name,
                'client_uri' => $client->client_uri,
                'registered_at' => $client->created_at?->toIso8601String(),
            ],
            'redirect' => [
                'scheme' => parse_url($request['redirect_uri'], PHP_URL_SCHEME),
                'host' => parse_url($request['redirect_uri'], PHP_URL_HOST),
            ],
            'suggested_agent_name' => $client->name,
            'suggested_client_type' => $this->guessClientType($client->name),
            'agents' => Agent::where('status', 'active')->withCount('permissions')->orderBy('name')->get()
                ->map(fn (Agent $a) => ['id' => $a->uuid, 'name' => $a->name, 'client_type' => $a->client_type, 'accounts' => $a->permissions_count]),
        ]]);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'agent_id' => ['nullable', 'uuid', 'required_without:new_agent_name'],
            'new_agent_name' => ['nullable', 'string', 'max:120', 'required_without:agent_id'],
            'client_type' => ['nullable', Rule::in(['claude', 'codex', 'grok', 'cursor', 'chatgpt', 'other'])],
        ]);

        if (! $this->server->parked($id)) {
            return response()->json(['message' => 'This sign-in request has expired. Start again from your AI client.'], 404);
        }

        $agent = ! empty($data['agent_id'])
            ? Agent::where('uuid', $data['agent_id'])->where('status', 'active')->firstOrFail()
            : $this->agents->create(['name' => $data['new_agent_name'], 'client_type' => $data['client_type'] ?? null, 'description' => 'Connected with OAuth sign-in.']);

        try {
            $redirect = $this->server->approve($id, $agent);
        } catch (OAuthError $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        return response()->json(['redirect' => $redirect, 'agent_id' => $agent->uuid]);
    }

    public function deny(string $id): JsonResponse
    {
        try {
            return response()->json(['redirect' => $this->server->deny($id)]);
        } catch (OAuthError $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }
    }

    private function guessClientType(string $name): string
    {
        $n = strtolower($name);
        foreach (['claude', 'chatgpt', 'codex', 'cursor', 'grok'] as $type) {
            if (str_contains($n, $type)) {
                return $type;
            }
        }

        return str_contains($n, 'openai') ? 'chatgpt' : 'other';
    }
}
