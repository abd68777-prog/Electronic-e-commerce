<?php

namespace App\Services;

use App\Enums\TraderSource;
use App\Enums\TraderStatus;
use App\Events\TraderApplied;
use App\Exceptions\ApiException;
use App\Models\TraderProfile;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Trader account status transitions. Each transition is a conditional update on the current
 * status plus a row in trader_status_history. This task adds apply and reapply; approve,
 * reject, suspend and the rest come with the admin traders task (T22).
 */
class TraderStatusService
{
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
