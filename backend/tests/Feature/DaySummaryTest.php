<?php

namespace Tests\Feature;

use App\Controllers\DayController;
use App\Services\SessionTracker;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use Tests\TestCase;

/**
 * GET /api/admin/day: sessioni, persone, operazioni e lead da mezzanotte.
 * Tempo bloccato alle 15:00 del 3/12/2026.
 */
class DaySummaryTest extends TestCase
{
    private const NOW = '2026-12-03 15:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::NOW);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function session(int $userId, string $started, string $last, array $extra = []): void
    {
        Capsule::table(SessionTracker::TABLE)->insert(array_merge([
            'token_hash' => hash('sha256', uniqid('', true)),
            'user_id' => $userId,
            'user_name' => "Utente $userId",
            'user_role' => 'user',
            'started_at' => $started,
            'last_activity_at' => $last,
            'expires_at' => '2026-12-10 00:00:00',
            'resumed' => 0,
        ], $extra));
    }

    private function audit(?int $userId, string $category, string $action, string $at, array $extra = []): void
    {
        Capsule::table('audit_logs')->insert(array_merge([
            'created_at' => $at,
            'channel' => 'api',
            'category' => $category,
            'action' => $action,
            'user_id' => $userId,
            'user_name' => $userId ? "Utente $userId" : null,
            'user_role' => $userId ? 'user' : null,
            'outcome' => 'ok',
        ], $extra));
    }

    private function day(): array
    {
        $admin = $this->createUser(['role' => 'admin']);
        $response = $this->request('GET', '/api/admin/day', null, [], $admin);
        $this->assertSame(200, $response->getStatusCode());
        $data = $this->json($response);
        // La richiesta stessa apre la sessione dell'admin: si toglie dai conteggi del test
        $data['sessions'] = array_values(array_filter($data['sessions'], fn($s) => $s['user_id'] !== $admin->id));
        $data['people'] = array_values(array_filter($data['people'], fn($p) => $p['user_id'] !== $admin->id));
        return $data;
    }

    public function test_solo_l_amministratore_apre_la_pagina(): void
    {
        $this->assertSame(401, $this->request('GET', '/api/admin/day')->getStatusCode());
        $this->assertSame(403, $this->request('GET', '/api/admin/day', null, [], $this->createUser(['role' => 'company']))->getStatusCode());
        $this->assertSame(403, $this->request('GET', '/api/admin/day', null, [], $this->createUser(['role' => 'user']))->getStatusCode());
        $this->assertSame(200, $this->request('GET', '/api/admin/day', null, [], $this->createUser(['role' => 'admin']))->getStatusCode());
    }

    public function test_stati_e_durate_delle_sessioni(): void
    {
        $this->session(101, '2026-12-03 14:00:00', '2026-12-03 14:57:00');                                   // app aperta
        $this->session(102, '2026-12-03 09:00:00', '2026-12-03 13:00:00');                                   // aperta, inattiva
        $this->session(103, '2026-12-03 08:00:00', '2026-12-03 09:15:00', ['ended_at' => '2026-12-03 09:15:00']); // uscito
        $this->session(104, '2026-12-03 02:00:00', '2026-12-03 06:00:00', ['expires_at' => '2026-12-03 14:00:00']); // scaduta
        $this->session(105, '2026-12-02 22:00:00', '2026-12-03 01:00:00');                                   // iniziata ieri
        $this->session(106, '2026-12-02 10:00:00', '2026-12-02 23:59:00');                                   // solo ieri: esclusa

        $data = $this->day();
        $byUser = collect($data['sessions'])->keyBy('user_id');

        $this->assertCount(5, $byUser);
        $this->assertFalse($byUser->has(106));
        $this->assertSame('active', $byUser[101]['status']);
        $this->assertSame(57 * 60, $byUser[101]['duration_seconds']);
        $this->assertSame('idle', $byUser[102]['status']);
        $this->assertSame(4 * 3600, $byUser[102]['duration_seconds']);
        $this->assertSame('ended', $byUser[103]['status']);
        $this->assertSame(75 * 60, $byUser[103]['duration_seconds']);
        $this->assertSame('expired', $byUser[104]['status']);
        $this->assertSame(4 * 3600, $byUser[104]['duration_seconds'], 'la sessione scaduta finisce all\'ultima attività');
        $this->assertSame('idle', $byUser[105]['status']);
        $this->assertTrue($byUser[105]['started_yesterday']);
        $this->assertSame(3600, $byUser[105]['duration_seconds'], 'conta da mezzanotte');

        // Aperte adesso = app aperta + aperta inattiva (più quella dell'admin che chiede)
        $open = collect($data['open_sessions'])->pluck('user_id')->sort()->values()->all();
        $this->assertSame([101, 102, 105], array_values(array_intersect($open, [101, 102, 103, 104, 105])));
        $this->assertSame(4, $data['summary']['open_now']);
        $this->assertSame(2, $data['summary']['active_now']);
    }

    public function test_tempo_di_una_persona_senza_contare_due_volte_le_sessioni_sovrapposte(): void
    {
        $this->session(7, '2026-12-03 09:00:00', '2026-12-03 10:00:00', ['ended_at' => '2026-12-03 10:00:00']);
        $this->session(7, '2026-12-03 09:30:00', '2026-12-03 10:30:00', ['ended_at' => '2026-12-03 10:30:00']);
        $this->session(7, '2026-12-03 12:00:00', '2026-12-03 12:10:00', ['ended_at' => '2026-12-03 12:10:00']);

        $person = collect($this->day()['people'])->firstWhere('user_id', 7);
        $this->assertSame(3, $person['sessions']);
        $this->assertSame(90 * 60 + 10 * 60, $person['seconds']);
        $this->assertSame('2026-12-03 09:00:00', $person['first_at']);
        $this->assertSame('2026-12-03 12:10:00', $person['last_at']);
        $this->assertSame(100 * 60, DayController::unionSeconds([[0, 3600], [1800, 5400], [10800, 11400]]));
    }

    public function test_operazioni_per_persona_e_per_tipo_senza_consultazioni_ne_voci_di_ieri(): void
    {
        $this->session(10, '2026-12-03 09:00:00', '2026-12-03 11:00:00');
        $this->audit(10, 'action', 'PUT /api/pages/{id}', '2026-12-03 09:10:00');
        $this->audit(10, 'action', 'PUT /api/pages/{id}', '2026-12-03 10:10:00');
        $this->audit(10, 'action', 'POST /api/pages', '2026-12-03 09:05:00');
        $this->audit(10, 'view', 'GET /api/pages', '2026-12-03 09:01:00');
        $this->audit(10, 'view', 'GET /api/pages/{id}', '2026-12-03 09:02:00');
        $this->audit(10, 'action', 'DELETE /api/pages/{id}', '2026-12-03 09:20:00', ['outcome' => 'denied']); // non riuscita
        $this->audit(10, 'action', 'PUT /api/pages/{id}', '2026-12-02 18:00:00');                           // ieri
        $this->audit(10, 'action', 'POST /api/auth/login', '2026-12-03 09:00:00');                          // accesso
        $this->audit(10, 'action', 'POST /api/auth/logout', '2026-12-03 11:00:00');                         // uscita
        $this->audit(10, 'access', 'login', '2026-12-03 09:00:00');
        $this->audit(10, 'change', 'page.updated', '2026-12-03 09:10:00');                                  // dettaglio della richiesta
        $this->audit(10, 'action', 'POST /api/media', '2026-12-03 09:30:00', ['channel' => 'console']);     // script
        $this->audit(null, 'action', 'POST /api/leads', '2026-12-03 09:40:00');                             // visitatore
        $this->audit(null, 'access', 'login_failed', '2026-12-03 08:59:00');
        // Persona con voci nel registro ma senza sessione tracciata (entrata prima del rilascio)
        $this->audit(11, 'action', 'POST /api/pages/{id}/duplicate', '2026-12-03 08:30:00');
        $this->audit(11, 'view', 'GET /api/pages', '2026-12-03 08:29:00');

        $data = $this->day();
        $people = collect($data['people'])->keyBy('user_id');

        $this->assertSame(3, $people[10]['operations']);
        $this->assertSame(2, $people[10]['views']);
        $this->assertSame(1, $people[10]['sessions']);
        $this->assertSame(1, $people[11]['operations']);
        $this->assertSame(1, $people[11]['views']);
        $this->assertSame(0, $people[11]['sessions']);
        $this->assertSame('2026-12-03 08:29:00', $people[11]['first_at']);

        $this->assertSame(4, $data['summary']['operations']);
        $this->assertSame(1, $data['summary']['logins']);
        $this->assertSame(1, $data['summary']['logins_failed']);

        $operations = $data['operations'];
        $this->assertSame('PUT /api/pages/{id}', $operations[0]['action']);
        $this->assertSame(2, $operations[0]['count']);
        $this->assertSame(1, $operations[0]['people']);
        $this->assertNotSame('PUT /api/pages/{id}', $operations[0]['label'], 'etichetta leggibile dal catalogo');
        $this->assertEqualsCanonicalizing(
            ['PUT /api/pages/{id}', 'POST /api/pages', 'POST /api/pages/{id}/duplicate'],
            array_column($operations, 'action')
        );
    }

    public function test_lead_di_oggi_per_azienda_con_prove_doppioni_e_bloccati(): void
    {
        $companyId = $this->createCompany('Agenzia Uno');
        $page1 = $this->createPage(['title' => 'Cucine', 'company_id' => $companyId]);
        $page2 = $this->createPage(['title' => 'Senza azienda']);

        $lead = fn($pageId, $host, $at) => Capsule::table('leads')->insert([
            'page_id' => $pageId, 'email' => uniqid() . '@example.test', 'origin_host' => $host,
            'created_at' => $at, 'updated_at' => $at,
        ]);
        $lead($page1, 'cucine.it', '2026-12-03 09:00:00');
        $lead($page1, 'cucine.it', '2026-12-03 10:00:00');
        $lead($page1, 'altro.it', '2026-12-03 11:00:00');
        $lead($page1, 'localhost', '2026-12-03 11:30:00');  // prova dall'anteprima
        $lead($page1, 'cucine.it', '2026-12-02 23:00:00');  // ieri
        $lead($page2, null, '2026-12-03 12:00:00');
        $this->audit(null, 'system', 'lead.duplicate', '2026-12-03 09:01:00', ['page_id' => $page1]);
        $this->audit(null, 'action', 'POST /api/leads', '2026-12-03 13:00:00', ['page_id' => $page2, 'outcome' => 'throttled']);
        $this->audit(null, 'action', 'POST /api/leads', '2026-12-03 13:01:00', ['page_id' => $page2, 'outcome' => 'throttled']);

        $data = $this->day();
        $leads = $data['leads'];

        $this->assertSame(4, $data['summary']['leads']);
        $this->assertSame(4, $leads['total']);
        $this->assertSame(1, $leads['preview']);
        $this->assertSame(1, $leads['duplicates']);
        $this->assertSame(2, $leads['throttled']);

        $rows = collect($leads['rows'])->keyBy('page_id');
        $this->assertSame('Agenzia Uno', $rows[$page1]['company']);
        $this->assertSame(3, $rows[$page1]['leads']);
        $this->assertSame([['host' => 'cucine.it', 'count' => 2], ['host' => 'altro.it', 'count' => 1]], $rows[$page1]['sites']);
        $this->assertNull($rows[$page2]['company']);
        $this->assertSame(2, $rows[$page2]['throttled']);
        $this->assertSame($page1, $leads['rows'][0]['page_id'], 'senza azienda in fondo');

        // Nessun dato dei visitatori nella risposta
        $this->assertStringNotContainsString('@example.test', json_encode($data));
    }
}
