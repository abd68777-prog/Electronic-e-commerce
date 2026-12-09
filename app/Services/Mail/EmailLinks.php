<?php

namespace App\Services\Mail;

use App\Models\Order;
use App\Models\User;

/**
 * The frontend links emails carry. Store links start with the recipient's language, like the
 * reset link of T07; panel links go to ADMIN_URL.
 */
class EmailLinks
{
    public function order(Order $order, string $locale): string
    {
        return $this->store($locale, 'account/orders/'.$order->number);
    }

    public function warranty(string $locale): string
    {
        return $this->store($locale, 'pages/warranty');
    }

    public function traderAccount(string $locale): string
    {
        return $this->store($locale, 'account/trader');
    }

    /**
     * Store accounts reset in the store, in their language; admin accounts in the panel.
     */
    public function passwordReset(User $user, string $token): string
    {
        $query = $this->tokenQuery($user, $token);

        return $user->isAdminUser()
            ? config('smartlife.admin_url').'/reset-password?'.$query
            : $this->store($user->preferredLocale(), 'auth/reset').'?'.$query;
    }

    public function staffInvite(User $user, string $token): string
    {
        return config('smartlife.admin_url').'/reset-password?'.$this->tokenQuery($user, $token);
    }

    private function store(string $locale, string $path): string
    {
        return config('smartlife.store_url').'/'.$locale.'/'.$path;
    }

    private function tokenQuery(User $user, string $token): string
    {
        return http_build_query(['token' => $token, 'email' => $user->getEmailForPasswordReset()]);
    }
}
