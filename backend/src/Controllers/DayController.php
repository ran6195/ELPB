<?php

namespace App\Controllers;

use App\Audit\AuditCatalog;
use App\Audit\Auditor;
use App\Services\SessionTracker;
use App\Utils\Hostname;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * "La giornata" (solo admin): cosa è successo da mezzanotte (ora italiana) a adesso.
 * Tutto calcolato a ogni richiesta, senza cache.
 *
 * - sessioni: tabella user_sessions (SessionTracker), una per token di accesso
 * - operazioni: voci del registro attività di categoria "Azione" (richieste non GET)
 *   riuscite, fatte da un utente dall'applicazione, esclusi accesso e uscita;
 *   le consultazioni (GET) sono contate a parte
 * - lead: arrivati da mezzanotte, per azienda e pagina; a parte le prove
 *   dall'anteprima, i doppioni ignorati e gli invii bloccati per troppi tentativi
 *
 * Nessun dato dei visitatori: solo nomi degli utenti dell'app, conteggi ed etichette.
 */
class DayController
{
    /** "App aperta": attività negli ultimi minuti (il frontend dà un segnale ogni 2) */
    public const APP_OPEN_MINUTES = 5;

    /** Intervallo del segnale di presenza del frontend (GET /api/auth/ping) */
    public const PRESENCE_MINUTES = 2;

    /** Rotte di "Azione" che non sono operazioni */
    private const NOT_OPERATIONS = ['POST /api/auth/login', 'POST /api/auth/logout'];

    public function index(Request $request, Response $response)
    {
        $user = $request->getAttribute('user');
        if (!$user || !$user->isAdmin()) {
            return $this->json($response, ['error' => 'Forbidden'], 403);
        }

        $now = Carbon::now();
        $midnight = $now->copy()->startOfDay();

        [$sessions, $sessionsAvailable] = $this->sessions($now, $midnight);
        $audit = $this->auditToday($now, $midnight);
        $people = $this->people($sessions, $audit['by_user']);
        $leads = $this->leads($now, $midnight);

        $open = array_values(array_filter($sessions, fn($s) => in_array($s['status'], ['active', 'idle'], true)));

        return $this->json($response, [
            'now' => $now->format('Y-m-d H:i:s'),
            'since' => $midnight->format('Y-m-d H:i:s'),
            'sessions_available' => $sessionsAvailable,
            'app_open_minutes' => self::APP_OPEN_MINUTES,
            'presence_minutes' => self::PRESENCE_MINUTES,
            'summary' => [
                'people' => count($people),
                'sessions' => count($sessions),
                'logins' => $audit['logins'],
                'logins_failed' => $audit['logins_failed'],
                'open_now' => count($open),
                'active_now' => count(array_filter($open, fn($s) => $s['status'] === 'active')),
                'operations' => array_sum(array_column($audit['operations'], 'count')),
                'views' => $audit['views'],
                'leads' => $leads['total'],
            ],
            'open_sessions' => $open,
            'people' => $people,
            'sessions' => array_reverse($sessions), // le più recenti prima
            'operations' => $audit['operations'],
            'leads' => $leads,
        ]);
    }

    /**
     * Sessioni con ultima attività da mezzanotte, in ordine di inizio. Durata da inizio
     * (al più mezzanotte) a fine o ultima attività. [sessioni, tabella disponibile]
     */
    private function sessions(Carbon $now, Carbon $midnight): array
    {
        try {
            $rows = Capsule::table(SessionTracker::TABLE)
                ->where('last_activity_at', '>=', $midnight->format('Y-m-d H:i:s'))
                ->where('started_at', '<=', $now->format('Y-m-d H:i:s'))
                ->orderBy('started_at')
                ->orderBy('id')
                ->get();
        } catch (\Throwable $e) {
            error_log('DayController: sessioni non disponibili: ' . $e->getMessage());
            return [[], false];
        }

        $sessions = [];
        foreach ($rows as $row) {
            $sessions[] = self::session($row, $now, $midnight);
        }
        return [$sessions, true];
    }

    /** Stato e durata di una sessione */
    public static function session(object $row, Carbon $now, Carbon $midnight): array
    {
        $started = Carbon::parse($row->started_at);
        $last = Carbon::parse($row->last_activity_at);
        $ended = $row->ended_at ? Carbon::parse($row->ended_at) : null;
        $expires = $row->expires_at ? Carbon::parse($row->expires_at) : null;

        if ($ended) {
            $status = 'ended';
        } elseif ($expires && $expires->lte($now)) {
            $status = 'expired';
        } elseif ($last->gte($now->copy()->subMinutes(self::APP_OPEN_MINUTES))) {
            $status = 'active';
        } else {
            $status = 'idle';
        }

        $from = $started->lt($midnight) ? $midnight->copy() : $started;
        $to = $ended ?? $last;
        if ($to->lt($from)) {
            $to = $from->copy();
        }

        return [
            'id' => (int) $row->id,
            'user_id' => (int) $row->user_id,
            'user_name' => $row->user_name,
            'role' => $row->user_role,
            'role_label' => AuditCatalog::role($row->user_role),
            'started_at' => $started->format('Y-m-d H:i:s'),
            'started_yesterday' => $started->lt($midnight),
            'last_activity_at' => $last->format('Y-m-d H:i:s'),
            'ended_at' => $ended?->format('Y-m-d H:i:s'),
            'expires_at' => $expires?->format('Y-m-d H:i:s'),
            'status' => $status,
            'remember' => $row->remember === null ? null : (bool) $row->remember,
            'resumed' => (bool) $row->resumed,
            'from' => $from->format('Y-m-d H:i:s'),
            'to' => $to->format('Y-m-d H:i:s'),
            'duration_seconds' => $to->getTimestamp() - $from->getTimestamp(),
        ];
    }

    /** Operazioni, consultazioni e accessi di oggi dal registro attività */
    private function auditToday(Carbon $now, Carbon $midnight): array
    {
        $result = ['logins' => 0, 'logins_failed' => 0, 'views' => 0, 'operations' => [], 'by_user' => []];

        try {
            $today = fn() => Capsule::table('audit_logs')
                ->where('created_at', '>=', $midnight->format('Y-m-d H:i:s'))
                ->where('created_at', '<=', $now->format('Y-m-d H:i:s.v'));

            $access = $today()->where('category', Auditor::ACCESS)
                ->whereIn('action', ['login', 'login_failed'])
                ->groupBy('action')
                ->selectRaw('action, COUNT(*) AS total')
                ->pluck('total', 'action');
            $result['logins'] = (int) ($access['login'] ?? 0);
            $result['logins_failed'] = (int) ($access['login_failed'] ?? 0);

            $rows = $today()
                ->whereNotNull('user_id')
                ->where('channel', 'api')
                ->whereIn('category', [Auditor::ACTION, Auditor::VIEW])
                ->whereNotIn('action', self::NOT_OPERATIONS)
                ->where(fn($q) => $q->where('category', Auditor::VIEW)->orWhere('outcome', 'ok'))
                ->groupBy('user_id', 'category', 'action')
                ->selectRaw('user_id, category, action, MAX(user_name) AS user_name, MAX(user_role) AS user_role, '
                    . 'COUNT(*) AS total, MIN(created_at) AS first_at, MAX(created_at) AS last_at')
                ->get();
        } catch (\Throwable $e) {
            error_log('DayController: registro attività non disponibile: ' . $e->getMessage());
            return $result;
        }

        $operations = [];
        foreach ($rows as $row) {
            $userId = (int) $row->user_id;
            $person = $result['by_user'][$userId] ?? [
                'user_name' => $row->user_name,
                'role' => $row->user_role,
                'operations' => 0,
                'views' => 0,
                'first_at' => $row->first_at,
                'last_at' => $row->last_at,
            ];
            $person['first_at'] = min($person['first_at'], $row->first_at);
            $person['last_at'] = max($person['last_at'], $row->last_at);

            if ($row->category === Auditor::VIEW) {
                $person['views'] += (int) $row->total;
                $result['views'] += (int) $row->total;
            } else {
                $person['operations'] += (int) $row->total;
                $operations[$row->action] ??= ['action' => $row->action, 'label' => AuditCatalog::ROUTES[$row->action] ?? $row->action, 'count' => 0, 'users' => []];
                $operations[$row->action]['count'] += (int) $row->total;
                $operations[$row->action]['users'][$userId] = true;
            }
            $result['by_user'][$userId] = $person;
        }

        $operations = array_map(function ($op) {
            $op['people'] = count($op['users']);
            unset($op['users']);
            return $op;
        }, array_values($operations));
        usort($operations, fn($a, $b) => $b['count'] <=> $a['count'] ?: strcmp($a['label'], $b['label']));
        $result['operations'] = $operations;

        return $result;
    }

    /**
     * Una riga per persona: chi ha sessioni di oggi e chi ha voci nel registro senza
     * sessioni tracciate (entrato prima del rilascio). Tempo = unione dei periodi
     * delle sue sessioni (due browser insieme non contano doppio).
     */
    private function people(array $sessions, array $auditByUser): array
    {
        $people = [];
        foreach ($sessions as $s) {
            $person = $people[$s['user_id']] ?? [
                'user_id' => $s['user_id'],
                'user_name' => $s['user_name'],
                'role' => $s['role'],
                'first_at' => $s['from'],
                'last_at' => $s['last_activity_at'],
                'sessions' => 0,
                'open_now' => false,
                'intervals' => [],
            ];
            $person['first_at'] = min($person['first_at'], $s['from']);
            $person['last_at'] = max($person['last_at'], $s['last_activity_at']);
            $person['sessions']++;
            $person['open_now'] = $person['open_now'] || $s['status'] === 'active';
            $person['intervals'][] = [strtotime($s['from']), strtotime($s['to'])];
            $people[$s['user_id']] = $person;
        }

        foreach ($auditByUser as $userId => $a) {
            $person = $people[$userId] ?? [
                'user_id' => $userId,
                'user_name' => $a['user_name'],
                'role' => $a['role'],
                'first_at' => substr($a['first_at'], 0, 19),
                'last_at' => substr($a['last_at'], 0, 19),
                'sessions' => 0,
                'open_now' => false,
                'intervals' => [],
            ];
            $person['first_at'] = min($person['first_at'], substr($a['first_at'], 0, 19));
            $person['last_at'] = max($person['last_at'], substr($a['last_at'], 0, 19));
            $people[$userId] = $person;
        }

        $list = [];
        foreach ($people as $userId => $person) {
            $person['seconds'] = self::unionSeconds($person['intervals']);
            unset($person['intervals']);
            $person['role_label'] = AuditCatalog::role($person['role']);
            $person['operations'] = $auditByUser[$userId]['operations'] ?? 0;
            $person['views'] = $auditByUser[$userId]['views'] ?? 0;
            $list[] = $person;
        }
        usort($list, fn($a, $b) => strcmp($a['first_at'], $b['first_at']));
        return $list;
    }

    /** Secondi coperti da un insieme di intervalli [inizio, fine] (timestamp) */
    public static function unionSeconds(array $intervals): int
    {
        usort($intervals, fn($a, $b) => $a[0] <=> $b[0]);
        $total = 0;
        $current = null;
        foreach ($intervals as [$from, $to]) {
            if ($current && $from <= $current[1]) {
                $current[1] = max($current[1], $to);
                continue;
            }
            if ($current) {
                $total += $current[1] - $current[0];
            }
            $current = [$from, $to];
        }
        return $total + ($current ? $current[1] - $current[0] : 0);
    }

    /**
     * Lead arrivati da mezzanotte per azienda e pagina, con i siti di provenienza.
     * A parte: prove dall'anteprima dell'app (non contano nel totale), doppioni
     * ignorati e invii bloccati per troppi tentativi (dal registro attività).
     */
    private function leads(Carbon $now, Carbon $midnight): array
    {
        $result = ['total' => 0, 'preview' => 0, 'duplicates' => 0, 'throttled' => 0, 'rows' => []];
        $from = $midnight->format('Y-m-d H:i:s');
        $to = $now->format('Y-m-d H:i:s');

        try {
            $leads = Capsule::table('leads')
                ->where('created_at', '>=', $from)
                ->where('created_at', '<=', $to)
                ->get(['page_id', 'origin_host']);
        } catch (\Throwable $e) {
            error_log('DayController: lead non disponibili: ' . $e->getMessage());
            return $result;
        }

        $byPage = [];
        $row = function ($pageId) use (&$byPage) {
            $key = $pageId === null ? 0 : (int) $pageId;
            return $byPage[$key] ??= ['page_id' => $pageId === null ? null : (int) $pageId, 'leads' => 0, 'preview' => 0, 'duplicates' => 0, 'throttled' => 0, 'sites' => []];
        };

        foreach ($leads as $lead) {
            $entry = $row($lead->page_id);
            if (Hostname::isAppHost($lead->origin_host)) {
                $entry['preview']++;
                $result['preview']++;
            } else {
                $entry['leads']++;
                $result['total']++;
                $site = $lead->origin_host ? Hostname::display($lead->origin_host) : '';
                $entry['sites'][$site] = ($entry['sites'][$site] ?? 0) + 1;
            }
            $byPage[$lead->page_id === null ? 0 : (int) $lead->page_id] = $entry;
        }

        try {
            $rejected = Capsule::table('audit_logs')
                ->where('created_at', '>=', $from)
                ->where('created_at', '<=', $now->format('Y-m-d H:i:s.v'))
                ->where(fn($q) => $q
                    ->where(fn($q) => $q->where('category', Auditor::SYSTEM)->where('action', 'lead.duplicate'))
                    ->orWhere(fn($q) => $q->where('action', 'POST /api/leads')->where('outcome', 'throttled')))
                ->groupBy('page_id', 'action')
                ->selectRaw('page_id, action, COUNT(*) AS total')
                ->get();
            foreach ($rejected as $r) {
                $entry = $row($r->page_id);
                $field = $r->action === 'lead.duplicate' ? 'duplicates' : 'throttled';
                $entry[$field] += (int) $r->total;
                $result[$field] += (int) $r->total;
                $byPage[$r->page_id === null ? 0 : (int) $r->page_id] = $entry;
            }
        } catch (\Throwable $e) {
            error_log('DayController: lead rifiutati non disponibili: ' . $e->getMessage());
        }

        $pageIds = array_filter(array_column($byPage, 'page_id'));
        $pages = $pageIds ? Capsule::table('pages')
            ->leftJoin('companies', 'companies.id', '=', 'pages.company_id')
            ->whereIn('pages.id', $pageIds)
            ->get(['pages.id', 'pages.title', 'pages.company_id', 'companies.name as company'])
            ->keyBy('id') : collect();

        foreach ($byPage as $entry) {
            $page = $entry['page_id'] ? $pages->get($entry['page_id']) : null;
            arsort($entry['sites']);
            $entry['page_title'] = $page->title ?? null;
            $entry['company_id'] = isset($page->company_id) ? (int) $page->company_id : null;
            $entry['company'] = $page->company ?? null;
            $entry['sites'] = array_map(fn($host, $count) => ['host' => $host, 'count' => $count], array_keys($entry['sites']), $entry['sites']);
            $result['rows'][] = $entry;
        }

        // Per azienda (senza azienda in fondo), dentro l'azienda le pagine con più lead
        usort($result['rows'], fn($a, $b) => ($a['company'] === null) <=> ($b['company'] === null)
            ?: strcasecmp((string) $a['company'], (string) $b['company'])
            ?: $b['leads'] <=> $a['leads']
            ?: strcasecmp((string) $a['page_title'], (string) $b['page_title']));

        return $result;
    }

    private function json(Response $response, $data, int $status = 200): Response
    {
        $response->getBody()->write(json_encode($data));
        return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
    }
}
