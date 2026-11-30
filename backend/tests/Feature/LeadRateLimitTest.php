<?php

namespace Tests\Feature;

use App\Audit\Auditor;
use App\Controllers\LeadController;
use App\Models\Lead;
use Tests\TestCase;

/**
 * Limite dei lead dallo stesso IP sulla stessa pagina (POST /api/leads).
 */
class LeadRateLimitTest extends TestCase
{
    private function sendLead(int $pageId, int $n, string $origin = 'https://sito-cliente.example'): int
    {
        $response = $this->request('POST', '/api/leads', [
            'page_id' => $pageId, 'name' => "Visitatore $n", 'email' => "visitatore$n@example.test",
        ], ['Origin' => $origin]);
        Auditor::get()->flush(); // come a fine richiesta: la voce "lead ricevuto" va nel registro
        return $response->getStatusCode();
    }

    public function test_oltre_il_limite_lo_stesso_ip_riceve_429_sulla_stessa_pagina(): void
    {
        $pageId = $this->createPage();
        $otherPage = $this->createPage();

        for ($n = 1; $n <= LeadController::RATE_LIMIT_LEADS; $n++) {
            $this->assertSame(201, $this->sendLead($pageId, $n));
        }

        $response = $this->request('POST', '/api/leads', [
            'page_id' => $pageId, 'name' => 'Ancora', 'email' => 'ancora@example.test',
        ], ['Origin' => 'https://sito-cliente.example']);
        $this->assertSame(429, $response->getStatusCode());
        $this->assertSame(LeadController::RATE_LIMIT_MESSAGE, $this->json($response)['error']);
        $this->assertSame(LeadController::RATE_LIMIT_LEADS, Lead::where('page_id', $pageId)->count());

        // Registrato come "Troppi tentativi" sulla pagina, senza dati del visitatore
        Auditor::get()->flush();
        $blocked = current(array_filter($this->auditEntries(), fn($e) => $e->action === 'POST /api/leads' && $e->status === 429));
        $this->assertSame(['throttled', $pageId], [$blocked->outcome, $blocked->page_id]);
        $this->assertStringNotContainsString('ancora@example.test', json_encode($blocked->toArray()));

        // Le altre pagine non sono toccate
        $this->assertSame(201, $this->sendLead($otherPage, 99));
    }

    public function test_i_lead_doppi_non_contano(): void
    {
        $pageId = $this->createPage();

        for ($i = 0; $i < LeadController::RATE_LIMIT_LEADS + 2; $i++) {
            $this->assertSame(201, $this->sendLead($pageId, 1));
        }
        $this->assertSame(201, $this->sendLead($pageId, 2));
        $this->assertSame(2, Lead::where('page_id', $pageId)->count());
    }

    public function test_le_prove_dall_anteprima_dell_app_non_hanno_limite(): void
    {
        $pageId = $this->createPage();

        for ($n = 1; $n <= LeadController::RATE_LIMIT_LEADS + 1; $n++) {
            $this->assertSame(201, $this->sendLead($pageId, $n, 'http://localhost:3000'));
        }
    }
}
