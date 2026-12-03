<?php

namespace Tests\Feature;

use App\Services\SessionTracker;
use App\Utils\JWTHandler;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use Tests\TestCase;

/**
 * Sessioni degli utenti (user_sessions): una riga per token, aperta dal login,
 * ultima attività al massimo una volta al minuto, chiusa da "Esci".
 */
class SessionTrackingTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sessions(): array
    {
        return Capsule::table(SessionTracker::TABLE)->orderBy('id')->get()->all();
    }

    private function get(string $uri, string $token)
    {
        return $this->request('GET', $uri, null, ['Authorization' => 'Bearer ' . $token]);
    }

    public function test_il_login_apre_la_riga_e_il_logout_la_chiude_con_la_durata_giusta(): void
    {
        $admin = $this->createUser(['role' => 'admin', 'name' => 'Anna Admin']);

        Carbon::setTestNow('2026-12-03 09:00:00');
        $login = $this->request('POST', '/api/auth/login', ['email' => $admin->email, 'password' => 'password-test', 'remember' => true]);
        $this->assertSame(200, $login->getStatusCode());
        $token = $this->json($login)['token'];

        $rows = $this->sessions();
        $this->assertCount(1, $rows);
        $this->assertSame(hash('sha256', $token), $rows[0]->token_hash);
        $this->assertSame('Anna Admin', $rows[0]->user_name);
        $this->assertSame('admin', $rows[0]->user_role);
        $this->assertSame('2026-12-03 09:00:00', $rows[0]->started_at);
        $this->assertSame('2026-12-03 09:00:00', $rows[0]->last_activity_at);
        $this->assertSame(1, (int) $rows[0]->remember);
        $this->assertSame(0, (int) $rows[0]->resumed);
        $this->assertSame('2027-01-02 09:00:00', $rows[0]->expires_at); // 30 giorni con "Ricordami"
        $this->assertNull($rows[0]->ended_at);

        Carbon::setTestNow('2026-12-03 10:30:00');
        $this->assertSame(204, $this->request('POST', '/api/auth/logout', null, ['Authorization' => 'Bearer ' . $token])->getStatusCode());

        $row = $this->sessions()[0];
        $this->assertSame('2026-12-03 10:30:00', $row->ended_at);
        $this->assertSame('2026-12-03 10:30:00', $row->last_activity_at);

        // Nella giornata: uscito, 1 ora e 30 minuti
        Carbon::setTestNow('2026-12-03 11:00:00');
        $other = $this->createUser(['role' => 'admin']);
        $day = $this->json($this->request('GET', '/api/admin/day', null, [], $other));
        $session = collect($day['sessions'])->firstWhere('user_id', $admin->id);
        $this->assertSame('ended', $session['status']);
        $this->assertSame(5400, $session['duration_seconds']);
    }

    public function test_login_senza_ricordami_e_senza_campo(): void
    {
        $user = $this->createUser();
        Carbon::setTestNow('2026-12-03 09:00:00');
        $this->request('POST', '/api/auth/login', ['email' => $user->email, 'password' => 'password-test', 'remember' => false]);
        $this->request('POST', '/api/auth/login', ['email' => $user->email, 'password' => 'wrong']);
        // Durata diversa (7 giorni): token diverso anche nello stesso secondo
        $this->request('POST', '/api/auth/login', ['email' => $user->email, 'password' => 'password-test']);

        $rows = $this->sessions();
        $this->assertCount(2, $rows, 'il login fallito non apre sessioni');
        $this->assertSame(0, (int) $rows[0]->remember);
        $this->assertNull($rows[1]->remember);
    }

    public function test_richieste_ravvicinate_non_riscrivono_l_ultima_attivita_prima_di_un_minuto(): void
    {
        $user = $this->createUser();
        $token = JWTHandler::encode(['id' => $user->id]);

        Carbon::setTestNow('2026-12-03 10:00:00');
        $this->get('/api/pages', $token);
        Carbon::setTestNow('2026-12-03 10:00:59');
        $this->get('/api/pages', $token);
        $this->assertSame('2026-12-03 10:00:00', $this->sessions()[0]->last_activity_at);

        Carbon::setTestNow('2026-12-03 10:01:00');
        $this->get('/api/auth/me', $token);
        $this->assertSame('2026-12-03 10:01:00', $this->sessions()[0]->last_activity_at);

        Carbon::setTestNow('2026-12-03 10:01:30');
        $this->get('/api/auth/ping', $token);
        $this->assertSame('2026-12-03 10:01:00', $this->sessions()[0]->last_activity_at);
        $this->assertCount(1, $this->sessions());
    }

    public function test_una_richiesta_senza_riga_crea_una_sessione_ripresa(): void
    {
        $user = $this->createUser(['name' => 'Ugo Utente', 'role' => 'company']);
        $token = JWTHandler::encode(['id' => $user->id], 3600);

        Carbon::setTestNow('2026-12-03 10:00:00');
        $this->assertSame(200, $this->get('/api/pages', $token)->getStatusCode());

        $rows = $this->sessions();
        $this->assertCount(1, $rows);
        $this->assertSame(1, (int) $rows[0]->resumed);
        $this->assertNull($rows[0]->remember);
        $this->assertSame((int) $user->id, (int) $rows[0]->user_id);
        $this->assertSame('Ugo Utente', $rows[0]->user_name);
        $this->assertSame('company', $rows[0]->user_role);
        $this->assertNotNull($rows[0]->expires_at, 'la scadenza viene dal token');
    }

    public function test_dopo_l_uscita_il_token_non_riapre_la_sessione(): void
    {
        $user = $this->createUser();
        $token = JWTHandler::encode(['id' => $user->id]);

        Carbon::setTestNow('2026-12-03 10:00:00');
        $this->get('/api/pages', $token);
        $this->request('POST', '/api/auth/logout', null, ['Authorization' => 'Bearer ' . $token]);
        Carbon::setTestNow('2026-12-03 10:05:00');
        $this->get('/api/pages', $token); // altra scheda rimasta aperta

        $rows = $this->sessions();
        $this->assertCount(1, $rows);
        $this->assertSame('2026-12-03 10:00:00', $rows[0]->ended_at);
        $this->assertSame('2026-12-03 10:00:00', $rows[0]->last_activity_at);
    }

    public function test_il_segnale_di_presenza_risponde_204_e_non_va_nel_registro(): void
    {
        $user = $this->createUser();
        $response = $this->request('GET', '/api/auth/ping', null, [], $user);
        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame(401, $this->request('GET', '/api/auth/ping')->getStatusCode());

        $this->assertSame(0, collect($this->auditEntries())->where('action', 'GET /api/auth/ping')->count());
        $this->assertCount(1, $this->sessions());
    }

    public function test_senza_la_tabella_delle_sessioni_l_applicazione_funziona(): void
    {
        $admin = $this->createUser(['role' => 'admin']);
        Capsule::statement('DROP TABLE ' . SessionTracker::TABLE);
        try {
            $login = $this->request('POST', '/api/auth/login', ['email' => $admin->email, 'password' => 'password-test', 'remember' => true]);
            $this->assertSame(200, $login->getStatusCode());
            $token = $this->json($login)['token'];

            $this->assertSame(200, $this->get('/api/pages', $token)->getStatusCode());
            $this->assertSame(204, $this->get('/api/auth/ping', $token)->getStatusCode());

            $day = $this->get('/api/admin/day', $token);
            $this->assertSame(200, $day->getStatusCode());
            $this->assertFalse($this->json($day)['sessions_available']);

            $this->assertSame(204, $this->request('POST', '/api/auth/logout', null, ['Authorization' => 'Bearer ' . $token])->getStatusCode());
        } finally {
            // La tabella torna come nella migration (stessa struttura dello SQL)
            Capsule::statement(file_get_contents(__DIR__ . '/../../database/sql/sessioni_utenti.sql'));
        }
    }
}
