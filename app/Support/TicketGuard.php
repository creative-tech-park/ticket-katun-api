<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Protects tickets that are already sold or printed. Their QR codes and manual codes depend on two
 * secrets in .env (the signing key and the pepper). The first check remembers a fingerprint of both in
 * the database; if a later update ships another .env, /health and tk:doctor report it at once.
 *
 * Only public keys and one-way hashes are stored, never a secret.
 */
final class TicketGuard
{
    private const KEY = 'int.ticket_guard'; // "int." settings are never sent to the browser

    /** @return array{ticket_qr_key_unchanged: bool, ticket_codes_unchanged: bool} */
    public static function check(): array
    {
        $keys = app(KeyRing::class);
        $id = (string) $keys->activeKeyId();
        $public = $keys->hasSecret() ? $keys->publicKey($keys->activeKeyId()) : null;
        $codes = Pepper::hash('ticket-guard');
        $saved = Setting::query()->where('key', self::KEY)->first()?->value;

        if (! is_array($saved)) {
            if ($public === null) {
                return ['ticket_qr_key_unchanged' => false, 'ticket_codes_unchanged' => true];
            }
            $saved = ['keys' => [$id => base64_encode($public)], 'codes' => $codes];
            Setting::put(self::KEY, $saved);
        } elseif ($public !== null && ! isset($saved['keys'][$id])) {
            // Planned rotation: a new key id. The old ids must stay verifiable (TICKET_PUBLIC_KEYS).
            $saved['keys'][$id] = base64_encode($public);
            Setting::put(self::KEY, $saved);
        }

        $same = $public !== null;
        foreach ($saved['keys'] as $keyId => $b64) {
            $now = $keys->publicKey((int) $keyId);
            $same = $same && $now !== null && hash_equals((string) $b64, base64_encode($now));
        }

        return ['ticket_qr_key_unchanged' => $same, 'ticket_codes_unchanged' => hash_equals((string) $saved['codes'], $codes)];
    }

    /** After a deliberate key change: accept the current keys as the new baseline. */
    public static function accept(): void
    {
        Setting::forget(self::KEY);
        self::check();
    }
}
