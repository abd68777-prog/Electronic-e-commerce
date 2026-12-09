<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The link a new staff member uses to set a first password, valid 48 hours (broker
 * staff_invites). A plain message for now: T27 gives every email its template.
 */
class StaffInvitation extends Notification
{
    public function __construct(public readonly string $token) {}

    /**
     * @return list<string>
     */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function url(User $notifiable): string
    {
        return config('smartlife.admin_url').'/reset-password?'.http_build_query([
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ]);
    }

    public function toMail(User $notifiable): MailMessage
    {
        $locale = $notifiable->preferredLocale();

        return (new MailMessage)
            ->subject(__('staff.invitation.subject', [], $locale))
            ->greeting(__('staff.invitation.greeting', ['name' => $notifiable->name], $locale))
            ->line(__('staff.invitation.intro', [], $locale))
            ->action(__('staff.invitation.action', [], $locale), $this->url($notifiable))
            ->line(__('staff.invitation.expiry', ['hours' => 48], $locale));
    }
}
