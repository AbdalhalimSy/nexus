<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class CreateOwner extends Command
{
    protected $signature = 'nexus:owner
        {email : Owner email address}
        {--name=Owner : Display name}
        {--reset : Reset the password of the existing owner}
        {--disable-2fa : With --reset, also remove two-factor authentication}';

    protected $description = 'Create the single SAYA Nexus owner account, or reset its password (there is no public registration).';

    public function handle(): int
    {
        $email = strtolower((string) $this->argument('email'));
        $existing = User::query()->first();

        if ($existing && ! $this->option('reset')) {
            $this->error('An owner already exists ('.$existing->email.'). SAYA Nexus is single-owner. Use --reset to change the password.');

            return self::FAILURE;
        }
        if ($this->option('reset') && (! $existing || $existing->email !== $email)) {
            $this->error('No owner with that email exists.');

            return self::FAILURE;
        }

        $password = $this->secret('Password (min 12 chars, letters and numbers)');
        $confirm = $this->secret('Confirm password');

        $validator = Validator::make(
            ['email' => $email, 'password' => $password, 'password_confirmation' => $confirm],
            ['email' => ['required', 'email'], 'password' => ['required', 'confirmed', Password::min(12)->letters()->numbers()]],
        );
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        if ($existing) {
            $existing->password = $password;
            if ($this->option('disable-2fa')) {
                $existing->two_factor_secret = null;
                $existing->two_factor_recovery_codes = null;
                $existing->two_factor_confirmed_at = null;
            }
            $existing->save();
            DB::table('sessions')->where('user_id', $existing->id)->delete();
            $this->info('Owner password reset. All sessions were signed out.');

            return self::SUCCESS;
        }

        User::create(['name' => (string) $this->option('name'), 'email' => $email, 'password' => $password]);
        $this->info('Owner account created for '.$email.'.');

        return self::SUCCESS;
    }
}
