<?php

declare(strict_types=1);

namespace App\Services\Boda\Safety;

use App\Models\Boda\BodaSafetyContact;
use App\Models\User;
use App\Services\Boda\DispatchResult;
use App\Support\Msisdn;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** A user's emergency contacts: at most max_contacts, Kenyan mobiles, unique per user. Served to both roles. */
final class SafetyContacts
{
    public const BAD_PHONE = 'Enter a Kenyan mobile number.';

    /** @return Collection<int, BodaSafetyContact> */
    public function list(int $userId): Collection
    {
        return BodaSafetyContact::where('user_id', $userId)->orderBy('id')->get();
    }

    public static function max(): int
    {
        return (int) config('boda.safety.max_contacts', 3);
    }

    /** +2547XXXXXXXX, or null when it is not a Kenyan mobile. */
    public static function phone(string $input): ?string
    {
        $msisdn = Msisdn::normalise($input);

        return $msisdn === null ? null : '+'.$msisdn;
    }

    /** $phone already normalised (+254...). */
    public function add(User $user, string $name, string $phone): DispatchResult
    {
        try {
            return DB::transaction(function () use ($user, $name, $phone): DispatchResult {
                DB::table('users')->where('id', $user->id)->lockForUpdate()->value('id');
                $existing = BodaSafetyContact::where('user_id', $user->id)->where('phone', $phone)->value('id');
                if ($existing !== null) {
                    return $this->exists((int) $existing);
                }
                if (BodaSafetyContact::where('user_id', $user->id)->count() >= self::max()) {
                    return DispatchResult::refused(409, 'You can have up to '.self::max().' emergency contacts.', 'contacts_full', ['max' => self::max()]);
                }
                $contact = BodaSafetyContact::create(['user_id' => $user->id, 'name' => $name, 'phone' => $phone]);

                return DispatchResult::ok(['contact' => $contact->view()], 201);
            });
        } catch (UniqueConstraintViolationException) {
            // Its message carries the phone: never reported.
            $id = BodaSafetyContact::where('user_id', $user->id)->where('phone', $phone)->value('id');

            return $this->exists((int) $id);
        }
    }

    /** $phone already normalised, or null to keep it. */
    public function update(User $user, int $id, ?string $name, ?string $phone): DispatchResult
    {
        $contact = BodaSafetyContact::where('id', $id)->where('user_id', $user->id)->first();
        if ($contact === null) {
            return self::notFound();
        }
        if ($phone !== null && $phone !== $contact->phone) {
            $taken = BodaSafetyContact::where('user_id', $user->id)->where('phone', $phone)->where('id', '<>', $id)->value('id');
            if ($taken !== null) {
                return $this->exists((int) $taken);
            }
            $contact->phone = $phone;
        }
        if ($name !== null) {
            $contact->name = $name;
        }
        try {
            $contact->save();
        } catch (UniqueConstraintViolationException) {
            $taken = BodaSafetyContact::where('user_id', $user->id)->where('phone', $phone)->value('id');

            return $this->exists((int) $taken);
        }

        return DispatchResult::ok(['contact' => $contact->view()]);
    }

    public function delete(User $user, int $id): DispatchResult
    {
        $deleted = BodaSafetyContact::where('id', $id)->where('user_id', $user->id)->delete();

        return $deleted > 0 ? DispatchResult::ok(['deleted' => true]) : self::notFound();
    }

    public static function notFound(): DispatchResult
    {
        return DispatchResult::refused(404, 'That contact was not found.', 'not_found');
    }

    private function exists(int $id): DispatchResult
    {
        return DispatchResult::refused(409, 'That number is already one of your contacts.', 'contact_exists', ['contact_id' => $id]);
    }
}
