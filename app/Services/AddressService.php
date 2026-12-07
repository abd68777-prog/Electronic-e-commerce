<?php

namespace App\Services;

use App\Models\Address;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The store user's delivery addresses. A user has at most one default address: the first one
 * becomes the default, a new default replaces the old one, and deleting the default makes the
 * newest remaining address the default. Orders keep a text copy, so deleting never touches them.
 */
class AddressService
{
    /**
     * @return Collection<int, Address>
     */
    public function listFor(User $user): Collection
    {
        return $user->addresses()
            ->with(['governorate', 'district'])
            ->orderByDesc('is_default')
            ->latest('id')
            ->get();
    }

    /**
     * Finds an address of the user; another user's address is NOT_FOUND.
     */
    public function findFor(User $user, int $id): Address
    {
        return $user->addresses()->with(['governorate', 'district'])->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $data  Validated AddressInput
     */
    public function create(User $user, array $data): Address
    {
        return DB::transaction(function () use ($user, $data): Address {
            $makeDefault = ($data['is_default'] ?? false) || ! $user->addresses()->exists();

            if ($makeDefault) {
                $this->clearDefault($user);
            }

            $address = $user->addresses()->create([...$this->attributes($data), 'is_default' => $makeDefault]);

            return $address->load(['governorate', 'district']);
        });
    }

    /**
     * @param  array<string, mixed>  $data  Validated AddressInput (fields may be omitted)
     */
    public function update(Address $address, array $data): Address
    {
        return DB::transaction(function () use ($address, $data): Address {
            $attributes = $this->attributes($data);

            if (($data['is_default'] ?? false) && ! $address->is_default) {
                $this->clearDefault($address->user);
                $attributes['is_default'] = true;
            }

            $address->update($attributes);

            return $address->load(['governorate', 'district']);
        });
    }

    public function delete(Address $address): void
    {
        DB::transaction(function () use ($address): void {
            $address->delete();

            if ($address->is_default) {
                $address->user->addresses()->latest('id')->first()?->update(['is_default' => true]);
            }
        });
    }

    private function clearDefault(User $user): void
    {
        $user->addresses()->where('is_default', true)->update(['is_default' => false]);
    }

    /**
     * Picks the stored fields; a chosen district clears the free-text district and vice versa.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $attributes = array_intersect_key($data, array_flip(['label', 'governorate_id', 'district_id', 'district_other', 'address_line', 'lat', 'lng']));

        if (! empty($attributes['district_id'])) {
            $attributes['district_other'] = null;
        } elseif (array_key_exists('district_other', $attributes) && $attributes['district_other'] !== null) {
            $attributes['district_id'] = null;
        }

        return $attributes;
    }
}
