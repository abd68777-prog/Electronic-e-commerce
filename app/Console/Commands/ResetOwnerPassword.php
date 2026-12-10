<?php

namespace App\Console\Commands;

use App\Services\Auth\AdminAuthService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Recovers the owner account from the server (lost mailbox, email not working):
 * docker compose -f compose.prod.yaml exec app php artisan owner:reset-password
 */
#[Signature('owner:reset-password')]
#[Description('Give the owner account a new random password and sign out every session')]
class ResetOwnerPassword extends Command
{
    public function handle(AdminAuthService $auth): int
    {
        $result = $auth->resetOwnerPassword();

        if ($result === null) {
            $this->error('There is no owner account. Set OWNER_* and run php artisan db:seed --force.');

            return self::FAILURE;
        }

        $this->info('New password for '.$result['email'].' (shown once, change it after signing in):');
        $this->line($result['password']);

        return self::SUCCESS;
    }
}
