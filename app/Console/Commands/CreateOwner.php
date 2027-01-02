<?php

namespace App\Console\Commands;

use App\Services\Auth\AdminAuthService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Adds another owner from the server, the only place an owner can be added:
 * docker compose -f compose.prod.yaml exec app php artisan owner:create name@example.com --name="Name"
 */
#[Signature('owner:create {email : An email no account uses yet} {--name= : The name shown in the panel}')]
#[Description('Add an owner account, with every ability, and print its password once')]
class CreateOwner extends Command
{
    public function handle(AdminAuthService $auth): int
    {
        try {
            $result = $auth->createOwner($this->argument('email'), $this->option('name'));
        } catch (ValidationException $exception) {
            foreach ($exception->validator->errors()->all() as $message) {
                $this->error($message);
            }
            $this->line('Nothing was created or changed.');

            return self::FAILURE;
        }

        $this->info('Owner '.$result['email'].' created. Password (shown once, change it after signing in):');
        $this->line($result['password']);

        return self::SUCCESS;
    }
}
