<?php

namespace App\Models;

use Eloquent;

class ParentDetail extends Eloquent
{
    protected $guarded = ['id', 'created_at', 'updated_at'];

    /** Where messages to the family go, besides the parent's account. */
    const CONTACTS = ['father_phone', 'father_email', 'mother_phone', 'mother_email', 'guardian_phone'];

    /**
     * Save the family's contacts with the parent's account. The same person's number or email is kept in both places:
     * changing it in one changes it in the other, so an old one is not written to again. Returns the account's fields.
     */
    public static function saveContacts(\App\User $parent, array $account, array $given): array
    {
        $d = self::where('user_id', $parent->id)->first();
        $same = function ($k, $a, $b) {
            if (!trim((string) $a) || !trim((string) $b)) return false;
            return $k === 'email' ? strcasecmp(trim($a), trim($b)) === 0 : \App\Support\Notices::normalisePhone((string) $a) === \App\Support\Notices::normalisePhone((string) $b);
        };
        $new = [];
        foreach (self::CONTACTS as $f) {
            $was = optional($d)->$f;
            $new[$f] = array_key_exists($f, $given) ? (trim((string) $given[$f]) ?: null) : $was;
            $k = substr($f, strrpos($f, '_') + 1);
            if (!array_key_exists($k, $account) || !$same($k, $was, $parent->$k)) continue;
            $accountChanged = !$same($k, $account[$k], $parent->$k);
            $detailChanged = !$same($k, $new[$f], $was);
            if ($accountChanged && !$detailChanged) $new[$f] = $account[$k] ?: null;
            elseif ($detailChanged && !$accountChanged && $new[$f]
                && ($k !== 'email' || !\App\User::where('email', $new[$f])->where('id', '!=', $parent->id)->exists())) $account[$k] = $new[$f];
        }
        if ($d) $d->update($new);
        elseif (array_filter($new)) self::create(['user_id' => $parent->id] + $new);

        return $account;
    }

    public static function fields(): array
    {
        $f = [];
        foreach (['father', 'mother'] as $p) {
            foreach (['name', 'phone', 'ghana_card', 'occupation', 'workplace', 'email', 'residential_address', 'postal_address'] as $k) {
                $f[] = "{$p}_{$k}";
            }
        }

        return array_merge($f, ['guardian_name', 'guardian_phone', 'guardian_ghana_card', 'guardian_relationship', 'guardian_address']);
    }
}
