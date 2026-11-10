<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\EmailAccount;
use App\Security\AuditLogger;
use App\Services\Email\MailOperationException;
use App\Services\Email\Providers\ProviderRegistry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class OAuthController extends Controller
{
    public function __construct(private readonly ProviderRegistry $providers, private readonly AuditLogger $audit) {}

    public function redirect(Request $request, string $provider): RedirectResponse
    {
        $adapter = $this->providers->oauth($provider);
        if (! $adapter->isConfigured()) {
            return redirect('/accounts?oauth_error='.urlencode($adapter->label().' OAuth is not configured on this server.'));
        }

        $data = $request->validate(['name' => ['nullable', 'string', 'max:120'], 'account' => ['nullable', 'uuid']]);
        $auth = $adapter->authorizationRequest();

        $request->session()->put('oauth.'.$provider, [
            'state' => $auth['state'],
            'verifier' => $auth['verifier'],
            'name' => $data['name'] ?? null,
            'account' => $data['account'] ?? null,
            'expires' => now()->addMinutes(10)->timestamp,
        ]);

        return redirect()->away($auth['url']);
    }

    public function callback(Request $request, string $provider): RedirectResponse
    {
        $adapter = $this->providers->oauth($provider);
        $pending = $request->session()->pull('oauth.'.$provider);

        if (! $pending || $pending['expires'] < time() || ! is_string($request->query('state')) || ! hash_equals($pending['state'], $request->query('state'))) {
            $this->audit->owner('security', 'oauth_state_mismatch', 'denied', ['provider' => $provider], severity: 'warning');

            return redirect('/accounts?oauth_error='.urlencode('OAuth session expired or state mismatch. Try again.'));
        }

        if ($request->query('error') || ! is_string($request->query('code'))) {
            return redirect('/accounts?oauth_error='.urlencode('Authorization was cancelled or denied.'));
        }

        try {
            $tokens = $adapter->exchangeCode($request->query('code'), $pending['verifier']);
        } catch (MailOperationException $e) {
            return redirect('/accounts?oauth_error='.urlencode($e->getMessage()));
        }

        if (! $tokens['email']) {
            return redirect('/accounts?oauth_error='.urlencode('The provider did not return an email address.'));
        }

        $account = $pending['account']
            ? EmailAccount::where('uuid', $pending['account'])->where('provider', $adapter->key())->first()
            : EmailAccount::where('email_address', $tokens['email'])->where('provider', $adapter->key())->first();

        if ($account && $account->email_address !== $tokens['email']) {
            return redirect('/accounts?oauth_error='.urlencode('Signed in as a different mailbox than the account being reconnected.'));
        }

        $account ??= new EmailAccount;
        $isNew = ! $account->exists;
        $account->name = $account->name ?: ($pending['name'] ?: $tokens['email']);
        $account->email_address = $tokens['email'];
        $account->provider = $adapter->key();
        $account->auth_type = 'oauth';
        $account->status = 'active';
        $account->imap_health = 'unknown';
        $account->smtp_health = 'unknown';
        $account->capabilities = $adapter->capabilities();
        $account->credentials = array_filter([
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'] ?? ($account->credentials['refresh_token'] ?? null),
            'expires_at' => $tokens['expires_at'],
        ]);
        $account->save();

        $this->audit->owner('account', $isNew ? 'oauth_account_connected' : 'oauth_account_reconnected', 'success', ['account' => $account->uuid, 'provider' => $provider], $account);

        return redirect('/accounts/'.$account->uuid.'?oauth=connected');
    }
}
