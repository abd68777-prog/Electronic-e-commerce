<?php

namespace App\Services;

use App\Enums\AuditType;
use App\Enums\TraderSource;
use App\Enums\TraderStatus;
use App\Enums\UserType;
use App\Events\TraderApplied;
use App\Events\TraderStatusChanged;
use App\Exceptions\ApiException;
use App\Models\TraderProfile;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Trader account status transitions. Each transition is a conditional update on the current
 * status plus a row in trader_status_history; when no row changes it is 409 STATE_CONFLICT with
 * details.status. The customer applies and reapplies (T06, T08); the panel approves, rejects,
 * suspends, reactivates and converts a customer by hand (T22). Panel decisions dispatch
 * TraderStatusChanged after the commit, for the emails (T27).
 */
class TraderStatusService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Applies for a trader account from "My account": a customer without a profile gets a pending
     * `upgrade` profile and stays a customer (still buying at retail while waiting); a rejected
     * profile is resubmitted. Any other state is STATE_CONFLICT.
     *
     * @param  array<string, mixed>  $data  Validated TraderApplicationRequest data
     */
    public function submitApplication(User $user, array $data, ?UploadedFile $crImage = null): TraderProfile
    {
        $profile = $user->traderProfile;

        return match (true) {
            $profile === null => $this->apply($user, $data, $crImage),
            $profile->status === TraderStatus::Rejected => $this->reapply($profile, $data, $crImage),
            default => throw ApiException::make('STATE_CONFLICT', 409, ['status' => $profile->status->value]),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function apply(User $user, array $data, ?UploadedFile $crImage = null): TraderProfile
    {
        $profile = DB::transaction(function () use ($user, $data, $crImage): TraderProfile {
            $this->updatePhone($user, $data);

            $profile = $user->traderProfile()->create([
                ...$this->shopAttributes($data),
                'cr_image_path' => $crImage ? $this->storeCrImage($user, $crImage) : null,
                'status' => TraderStatus::Pending,
                'source' => TraderSource::Upgrade,
                'submitted_at' => now(),
            ]);

            $this->recordTransition($profile, null, TraderStatus::Pending, $user);

            TraderApplied::dispatch($profile, false);

            return $profile;
        });

        return $profile->load(['governorate', 'district']);
    }

    /**
     * Resubmits a rejected application with new shop details, as many times as needed.
     *
     * @param  array<string, mixed>  $data
     */
    public function reapply(TraderProfile $profile, array $data, ?UploadedFile $crImage = null): TraderProfile
    {
        DB::transaction(function () use ($profile, $data, $crImage): void {
            $attributes = [
                ...$this->shopAttributes($data),
                'status' => TraderStatus::Pending,
                'submitted_at' => now(),
            ];

            if ($crImage) {
                $attributes['cr_image_path'] = $this->storeCrImage($profile->user, $crImage);
            }

            $updated = TraderProfile::query()
                ->whereKey($profile->getKey())
                ->where('status', TraderStatus::Rejected)
                ->update($attributes);

            if ($updated !== 1) {
                throw ApiException::make('STATE_CONFLICT', 409);
            }

            $this->updatePhone($profile->user, $data);
            $this->recordTransition($profile, TraderStatus::Rejected, TraderStatus::Pending, $profile->user);

            TraderApplied::dispatch($profile->refresh(), true);
        });

        return $profile->refresh()->load(['governorate', 'district']);
    }

    /**
     * pending → approved; the account becomes a trader and sees wholesale prices at once.
     */
    public function approve(TraderProfile $profile, User $admin): TraderProfile
    {
        return $this->decide($profile, TraderStatus::Pending, TraderStatus::Approved, $admin);
    }

    public function reject(TraderProfile $profile, User $admin, string $reason): TraderProfile
    {
        return $this->decide($profile, TraderStatus::Pending, TraderStatus::Rejected, $admin, $reason);
    }

    /**
     * approved → suspended. The trader stays signed in (tokens are kept) and is priced at retail.
     */
    public function suspend(TraderProfile $profile, User $admin, string $reason): TraderProfile
    {
        return $this->decide($profile, TraderStatus::Approved, TraderStatus::Suspended, $admin, $reason);
    }

    public function reactivate(TraderProfile $profile, User $admin): TraderProfile
    {
        return $this->decide($profile, TraderStatus::Suspended, TraderStatus::Approved, $admin);
    }

    /**
     * Makes a customer an approved trader by hand (source manual): creates the profile, or
     * replaces a rejected one. Anyone else is STATE_CONFLICT.
     *
     * @param  array<string, mixed>  $shop  Validated ShopInput
     */
    public function convertToTrader(User $user, array $shop, User $admin): TraderProfile
    {
        $profile = DB::transaction(function () use ($user, $shop, $admin): TraderProfile {
            $current = $user->traderProfile()->lockForUpdate()->first();
            $from = $current?->status;

            if ($user->type !== UserType::Customer || ($current !== null && $from !== TraderStatus::Rejected)) {
                throw ApiException::make('STATE_CONFLICT', 409, ['status' => $from?->value]);
            }

            $attributes = [
                ...$this->shopAttributes($shop),
                'status' => TraderStatus::Approved,
                'source' => TraderSource::Manual,
                'last_reason' => null,
                'decided_at' => now(),
                'decided_by' => $admin->id,
            ];

            $profile = $current === null
                ? $user->traderProfile()->create([...$attributes, 'submitted_at' => now()])
                : tap($current)->update($attributes);

            $user->forceFill(['type' => UserType::Trader])->save();
            $this->recordTransition($profile, $from, TraderStatus::Approved, $admin);

            $this->audit->log(AuditType::Trader, 'trader.converted', 'trader', ['status' => $from?->value], [
                'status' => TraderStatus::Approved->value,
                'source' => TraderSource::Manual->value,
                'shop_name' => $profile->shop_name,
            ], $user->id);
            TraderStatusChanged::dispatch($profile, $from, TraderStatus::Approved);

            return $profile;
        });

        return $profile->refresh();
    }

    /**
     * Stores a commercial register image on the private disk.
     */
    public function storeCrImage(User $user, UploadedFile $image): string
    {
        $extension = $image->guessExtension() ?? $image->getClientOriginalExtension();

        return $image->storeAs("trader-docs/{$user->id}", Str::uuid().'.'.$extension, ['disk' => 'local']);
    }

    public function recordTransition(TraderProfile $profile, ?TraderStatus $from, TraderStatus $to, User $actor, ?string $reason = null): void
    {
        $profile->statusHistory()->create([
            'from_status' => $from,
            'to_status' => $to,
            'actor_id' => $actor->id,
            'reason' => $reason,
        ]);
    }

    /**
     * One panel decision: a conditional update from $from, the history row and the event.
     */
    private function decide(TraderProfile $profile, TraderStatus $from, TraderStatus $to, User $admin, ?string $reason = null): TraderProfile
    {
        DB::transaction(function () use ($profile, $from, $to, $admin, $reason): void {
            $updated = TraderProfile::query()
                ->whereKey($profile->getKey())
                ->where('status', $from)
                ->update([
                    'status' => $to,
                    'decided_at' => now(),
                    'decided_by' => $admin->id,
                    ...($reason !== null ? ['last_reason' => $reason] : []),
                    'updated_at' => now(),
                ]);

            if ($updated !== 1) {
                throw ApiException::make('STATE_CONFLICT', 409, ['status' => TraderProfile::query()->whereKey($profile->getKey())->value('status')?->value]);
            }

            if ($to === TraderStatus::Approved && $profile->user->type !== UserType::Trader) {
                $profile->user->forceFill(['type' => UserType::Trader])->save();
            }

            $this->recordTransition($profile, $from, $to, $admin, $reason);

            $this->audit->log(AuditType::Trader, 'trader.'.self::auditVerb($from, $to), 'trader', ['status' => $from->value], [
                'status' => $to->value,
                ...($reason !== null ? ['reason' => $reason] : []),
            ], $profile->user_id);
            TraderStatusChanged::dispatch($profile->refresh(), $from, $to, $reason);
        });

        return $profile->refresh();
    }

    private static function auditVerb(TraderStatus $from, TraderStatus $to): string
    {
        return match ($to) {
            TraderStatus::Approved => $from === TraderStatus::Suspended ? 'reactivated' : 'approved',
            TraderStatus::Rejected => 'rejected',
            TraderStatus::Suspended => 'suspended',
            default => $to->value,
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function updatePhone(User $user, array $data): void
    {
        if (! empty($data['phone'])) {
            $user->update(['phone' => $data['phone']]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function shopAttributes(array $data): array
    {
        return [
            'shop_name' => $data['shop_name'],
            'governorate_id' => $data['governorate_id'],
            'district_id' => $data['district_id'] ?? null,
            'district_other' => isset($data['district_id']) ? null : ($data['district_other'] ?? null),
            'address' => $data['address'],
        ];
    }
}
