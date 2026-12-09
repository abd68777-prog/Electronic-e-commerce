<?php

namespace App\Models;

use App\Enums\EmailEvent;
use App\Enums\TraderSource;
use App\Enums\TraderStatus;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Services\Mail\EmailLinks;
use App\Services\Mail\MailService;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use LogicException;

class User extends Authenticatable implements HasLocalePreference
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
        'type',
        'status',
        'blocked_reason',
        'blocked_by',
        'blocked_at',
        'locale',
        'last_login_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
    ];

    /**
     * There is exactly one owner account: creating (or promoting) a second one fails.
     */
    protected static function booted(): void
    {
        static::saving(function (User $user): void {
            if ($user->type !== UserType::Owner || ! $user->isDirty('type')) {
                return;
            }

            $anotherOwnerExists = static::query()
                ->where('type', UserType::Owner)
                ->when($user->exists, fn ($query) => $query->whereKeyNot($user->getKey()))
                ->exists();

            if ($anotherOwnerExists) {
                throw new LogicException('Only one owner account is allowed.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'type' => UserType::class,
            'status' => UserStatus::class,
            'blocked_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    /**
     * Emails are stored in lower case.
     *
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $value): string => mb_strtolower(trim($value)));
    }

    /**
     * Customers and traders use the store; owner and staff use the admin panel.
     */
    public function isStoreUser(): bool
    {
        return in_array($this->type, [UserType::Customer, UserType::Trader], true);
    }

    public function isBlocked(): bool
    {
        return $this->status === UserStatus::Blocked;
    }

    /**
     * Everyone but a trader who signed up as a trader and is still pending review. A customer who
     * applied for an upgrade keeps ordering at retail meanwhile, and so does a signup trader who was
     * rejected and applied again (only the first application blocks checkout).
     */
    public function canCheckout(): bool
    {
        $profile = $this->traderProfile;

        if (! ($this->type === UserType::Trader
            && $profile?->source === TraderSource::Signup
            && $profile->status === TraderStatus::Pending)) {
            return true;
        }

        return $profile->statusHistory()
            ->where(fn ($history) => $history->where('to_status', TraderStatus::Rejected)->orWhere('from_status', TraderStatus::Rejected))
            ->exists();
    }

    /** Owner or staff: an admin panel account. */
    public function isAdminUser(): bool
    {
        return in_array($this->type, [UserType::Owner, UserType::Staff], true);
    }

    /** A staff member whose panel access was turned off. */
    public function isDisabled(): bool
    {
        return $this->status === UserStatus::Disabled;
    }

    /**
     * The password reset email (password.reset, T27): rendered by the frontend and sent through
     * MailService, with the store's or the panel's link (EmailLinks), valid 60 minutes.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification($token): void
    {
        app(MailService::class)->send(EmailEvent::PasswordReset, $this, [
            'links' => ['reset' => app(EmailLinks::class)->passwordReset($this, $token)],
            'expires_in_minutes' => (int) config('auth.passwords.users.expire'),
        ]);
    }

    /**
     * Emails and notifications go out in the user's own language.
     */
    public function preferredLocale(): string
    {
        return $this->locale ?? config('app.locale');
    }

    /**
     * @return HasOne<TraderProfile, $this>
     */
    public function traderProfile(): HasOne
    {
        return $this->hasOne(TraderProfile::class);
    }

    /**
     * @return HasMany<Address, $this>
     */
    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class);
    }

    /**
     * @return HasOne<Cart, $this>
     */
    public function cart(): HasOne
    {
        return $this->hasOne(Cart::class);
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function blockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blocked_by');
    }
}
