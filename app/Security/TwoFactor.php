<?php

namespace App\Security;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

class TwoFactor
{
    private Google2FA $engine;

    public function __construct()
    {
        $this->engine = new Google2FA;
    }

    public function generateSecret(): string
    {
        return $this->engine->generateSecretKey(32);
    }

    public function otpauthUri(User $user, string $secret): string
    {
        return $this->engine->getQRCodeUrl(config('nexus.name'), $user->email, $secret);
    }

    public function verifySecret(string $secret, string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';

        return preg_match('/^\d{6}$/', $code) === 1 && $this->engine->verifyKey($secret, $code, 1);
    }

    public function verify(User $user, string $code): bool
    {
        if (! $user->two_factor_secret || ! $this->verifySecret($user->two_factor_secret, $code)) {
            return false;
        }

        // Prevent replay of the same code within its validity window.
        return Cache::add('2fa-used:'.$user->id.':'.preg_replace('/\s+/', '', $code), true, 120);
    }

    /** @return list<string> */
    public function generateRecoveryCodes(): array
    {
        return array_map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)), range(1, 8));
    }

    public function useRecoveryCode(User $user, string $code): bool
    {
        $codes = $user->two_factor_recovery_codes ?? [];
        $code = Str::lower(trim($code));

        foreach ($codes as $i => $stored) {
            if (hash_equals($stored, $code)) {
                unset($codes[$i]);
                $user->two_factor_recovery_codes = array_values($codes);
                $user->save();

                return true;
            }
        }

        return false;
    }
}
