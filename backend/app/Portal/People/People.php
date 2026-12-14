<?php

declare(strict_types=1);

namespace App\Portal\People;

use App\Models\Person;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Finding and creating people. A user gets their person on demand (when first added
 * to a section), so admin-only users never need one.
 */
class People
{
    /**
     * The user's person, created from their name and email and linked if they have none.
     * A person without an account who already has the same email is linked instead.
     */
    public function forUser(User $user): Person
    {
        $person = DB::transaction(function () use ($user): Person {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->person_id !== null && ($person = Person::find($locked->person_id)) !== null) {
                return $person;
            }

            $match = $this->findByEmail((string) $locked->email);

            $person = $match !== null && ! $match->hasAccount()
                ? $match
                : Person::create([
                    'first_name' => $locked->first_name,
                    'last_name' => $locked->last_name,
                    // The email is unique on people; one held by another account's person is left off.
                    'email' => $match === null ? $this->normaliseEmail((string) $locked->email) : null,
                ]);

            $locked->forceFill(['person_id' => $person->getKey()])->save();

            return $person;
        });

        // Keep the caller's instance in step, so its relations see the link straight away.
        $user->forceFill(['person_id' => $person->getKey()])->syncOriginalAttribute('person_id');
        $user->setRelation('person', $person);

        return $person;
    }

    /** Deletes a person who is in no section and has no account. */
    public function pruneOrphan(Person $person): void
    {
        if (! $person->sections()->exists() && ! $person->hasAccount()) {
            $person->delete();
        }
    }

    public function findByEmail(string $email): ?Person
    {
        $email = $this->normaliseEmail($email);

        if ($email === null) {
            return null;
        }

        return Person::query()->whereRaw('lower(email) = ?', [$email])->first();
    }

    private function normaliseEmail(string $email): ?string
    {
        $email = mb_strtolower(trim($email));

        return $email === '' ? null : $email;
    }
}
