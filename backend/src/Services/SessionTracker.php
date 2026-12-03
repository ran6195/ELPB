<?php

namespace App\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;

/**
 * Sessioni degli utenti (tabella user_sessions), per la pagina "La giornata".
 *
 * L'app non ha sessioni sul server: si entra con un token JWT che il browser conserva
 * e che non si rinnova. Una sessione è quindi un token: la riga si riconosce
 * dall'hash del token (indice univoco), la scadenza è quella del token.
 *
 * - login: crea la riga (start)
 * - ogni richiesta autenticata: un solo INSERT … ON DUPLICATE KEY UPDATE, senza letture,
 *   che sposta l'ultima attività solo se è passato più di un minuto (touch). Se la riga
 *   non c'è (token emesso prima del tracciamento) la crea con resumed = 1
 * - "Esci": chiude la riga (end)
 *
 * Non deve mai rompere l'applicazione: ogni errore finisce solo in error_log, anche
 * se la tabella non esiste.
 */
class SessionTracker
{
    public const TABLE = 'user_sessions';

    /** L'ultima attività si riscrive al massimo una volta in questo intervallo */
    public const ACTIVITY_GAP_SECONDS = 60;

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Accesso con email e password */
    public static function start(User $user, string $token, int $ttl, ?bool $remember, ?string $ip, ?string $userAgent): void
    {
        self::safely('start', function () use ($user, $token, $ttl, $remember, $ip, $userAgent) {
            $now = Carbon::now();
            Capsule::table(self::TABLE)->insertOrIgnore(self::row($user, $token, $now, $now->copy()->addSeconds($ttl), $ip, $userAgent) + [
                'remember' => $remember === null ? null : (int) $remember,
                'resumed' => 0,
            ]);
        });
    }

    /** Richiesta autenticata: $expiresAt è la scadenza del token (exp) */
    public static function touch(User $user, string $token, ?int $expiresAt, ?string $ip, ?string $userAgent): void
    {
        self::safely('touch', function () use ($user, $token, $expiresAt, $ip, $userAgent) {
            $now = Carbon::now();
            $row = self::row($user, $token, $now, $expiresAt ? Carbon::createFromTimestamp($expiresAt) : null, $ip, $userAgent)
                + ['remember' => null, 'resumed' => 1];
            $columns = array_keys($row);
            $sql = sprintf(
                'INSERT INTO `%s` (`%s`) VALUES (%s) ON DUPLICATE KEY UPDATE '
                . '`last_activity_at` = IF(`ended_at` IS NULL AND `last_activity_at` <= ?, ?, `last_activity_at`)',
                self::TABLE,
                implode('`, `', $columns),
                implode(', ', array_fill(0, count($columns), '?'))
            );
            $bindings = array_values($row);
            $bindings[] = $now->copy()->subSeconds(self::ACTIVITY_GAP_SECONDS)->format('Y-m-d H:i:s');
            $bindings[] = $now->format('Y-m-d H:i:s');
            Capsule::connection()->statement($sql, $bindings);
        });
    }

    /** "Esci": chiude la sessione del token */
    public static function end(string $token): void
    {
        self::safely('end', function () use ($token) {
            $now = Carbon::now()->format('Y-m-d H:i:s');
            Capsule::table(self::TABLE)
                ->where('token_hash', self::hash($token))
                ->whereNull('ended_at')
                ->update(['ended_at' => $now, 'last_activity_at' => $now]);
        });
    }

    private static function row(User $user, string $token, Carbon $now, ?Carbon $expiresAt, ?string $ip, ?string $userAgent): array
    {
        return [
            'token_hash' => self::hash($token),
            'user_id' => $user->id,
            'user_name' => mb_substr((string) $user->name, 0, 255),
            'user_role' => mb_substr((string) $user->role, 0, 20),
            'started_at' => $now->format('Y-m-d H:i:s'),
            'last_activity_at' => $now->format('Y-m-d H:i:s'),
            'expires_at' => $expiresAt?->format('Y-m-d H:i:s'),
            'ip' => $ip !== null && $ip !== '' ? substr($ip, 0, 45) : null,
            'user_agent' => $userAgent !== null && $userAgent !== '' ? mb_substr($userAgent, 0, 250) : null,
        ];
    }

    private static function safely(string $what, callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            error_log("SessionTracker::$what: sessione non registrata: " . $e->getMessage());
        }
    }
}
