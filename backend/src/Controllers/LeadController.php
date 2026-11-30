<?php

namespace App\Controllers;

use App\Audit\Auditor;
use App\Audit\ExportEvents;
use App\Audit\PublicationEvents;
use App\Models\Domain;
use App\Models\Lead;
use App\Models\Page;
use App\Services\EmailService;
use App\Utils\Hostname;
use Illuminate\Database\Capsule\Manager as Capsule;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class LeadController
{
    /** Un lead identico entro questi minuti è un nuovo invio dello stesso modulo */
    private const DUPLICATE_WINDOW_MINUTES = 10;

    /**
     * Lead accettati dallo stesso IP sulla stessa pagina nella finestra: oltre si risponde 429.
     * Il modulo invia dal browser del visitatore, quindi l'IP è il suo (non quello del sito).
     * Largo apposta: più persone possono uscire dallo stesso IP (uffici, operatori mobili).
     */
    public const RATE_LIMIT_LEADS = 5;
    public const RATE_LIMIT_MINUTES = 10;
    public const RATE_LIMIT_MESSAGE = 'Troppi invii ravvicinati da questa connessione. Riprova tra qualche minuto.';

    public function index(Request $request, Response $response)
    {
        // Get authenticated user from middleware
        $user = $request->getAttribute('user');

        if (!$user) {
            $response->getBody()->write(json_encode(['error' => 'Unauthorized']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(401);
        }

        $leads = self::visibleTo($user)
            ->with(['page' => fn($q) => $q->withTrashed()->with('domains:id,hostname'), 'domain:id,hostname,label'])
            ->orderBy('created_at', 'desc')
            ->get();

        foreach ($leads as $lead) {
            $lead->setAttribute('origin_status', $lead->originStatus());
        }

        $response->getBody()->write(json_encode($leads));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * GET /api/leads/{id}
     * Dettaglio di un lead, chiamato all'apertura della scheda nei pannelli: la consultazione
     * resta nel registro attività con lead, pagina e azienda.
     */
    public function show(Request $request, Response $response, $args)
    {
        $user = $request->getAttribute('user');

        if (!Lead::whereKey($args['id'])->exists()) {
            $response->getBody()->write(json_encode(['error' => 'Lead not found']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
        }

        $lead = self::visibleTo($user)
            ->with(['page' => fn($q) => $q->withTrashed()->with('domains:id,hostname'), 'domain:id,hostname,label'])
            ->find($args['id']);
        if (!$lead) {
            $response->getBody()->write(json_encode(['error' => 'Forbidden']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
        }

        $lead->setAttribute('origin_status', $lead->originStatus());
        $response->getBody()->write(json_encode($lead));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * GET /api/leads/calendar?mese=AAAA-MM&pannello=admin|company
     * Il calendario usa i lead già caricati: questa rotta serve solo a registrare nel
     * registro attività quale mese è stato consultato (si legge dall'URL della voce).
     */
    public function calendarView(Request $request, Response $response)
    {
        $month = $request->getQueryParams()['mese'] ?? '';
        if (!is_string($month) || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            $response->getBody()->write(json_encode(['error' => 'mese deve essere nel formato AAAA-MM']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }
        return $response->withStatus(204);
    }

    /**
     * POST /api/leads/exports
     * L'export CSV dei lead si crea nel browser: questa rotta lo registra nel registro
     * attività prima del download (id dei lead esportati, pannello, filtri usati).
     * Gli id non visibili all'utente vengono scartati e contati.
     */
    public function logExport(Request $request, Response $response)
    {
        $user = $request->getAttribute('user');
        $data = json_decode((string) $request->getBody(), true) ?: [];

        $ids = $data['lead_ids'] ?? null;
        if (!is_array($ids) || !$ids || count($ids) > 50000) { // sotto il limite di 65535 parametri di MySQL
            $response->getBody()->write(json_encode(['error' => 'lead_ids deve essere un elenco non vuoto']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($id) => $id > 0)));

        $leads = self::visibleTo($user)
            ->with(['page' => fn($q) => $q->withTrashed()->select('id', 'title', 'company_id')])
            ->whereIn('id', $ids)
            ->get(['id', 'page_id']);

        $panel = in_array($data['panel'] ?? null, ['admin', 'company'], true) ? $data['panel'] : null;
        ExportEvents::leadsExported($user, $leads, count($ids) - $leads->count(), $panel ?? 'unknown', self::exportFilters($data['filters'] ?? null));

        $response->getBody()->write(json_encode(['logged' => $leads->count()]));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /** Lead visibili: admin tutti, altri quelli delle pagine della propria azienda (anche archiviate) */
    private static function visibleTo($user)
    {
        if ($user->role === 'admin') {
            return Lead::query();
        }
        if (!$user->company_id) {
            return Lead::whereRaw('1 = 0');
        }
        return Lead::whereHas('page', fn($query) => $query->withTrashed()->where('company_id', $user->company_id));
    }

    /**
     * Filtri dell'elenco al momento dell'export. Della ricerca libera si registra solo
     * che c'era: può contenere nome, email o telefono di un visitatore.
     */
    private static function exportFilters($filters): array
    {
        if (!is_array($filters)) {
            return [];
        }
        $clean = [];
        foreach (['page_id', 'site', 'status', 'appointment'] as $key) {
            if (isset($filters[$key]) && is_scalar($filters[$key]) && $filters[$key] !== '') {
                $clean[$key] = mb_substr((string) $filters[$key], 0, 255);
            }
        }
        if (!empty($filters['text'])) {
            $clean['text_search'] = true;
        }
        return $clean;
    }

    public function addNote(Request $request, Response $response, $args)
    {
        $leadId = $args['id'];
        $user = $request->getAttribute('user');

        if (!$user) {
            $response->getBody()->write(json_encode(['error' => 'Unauthorized']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(401);
        }

        $data = json_decode($request->getBody()->getContents(), true);
        $noteText = trim($data['note'] ?? '');

        if (empty($noteText)) {
            $response->getBody()->write(json_encode(['error' => 'Note text is required']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        $lead = Lead::with('page')->find($leadId);
        if (!$lead) {
            $response->getBody()->write(json_encode(['error' => 'Lead not found']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
        }

        // Check permissions
        if ($user->role !== 'admin' && $user->company_id) {
            if (!$lead->page || $lead->page->company_id !== $user->company_id) {
                $response->getBody()->write(json_encode(['error' => 'Forbidden']));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
            }
        }

        $metadata = $lead->metadata ?? [];
        $notes = $metadata['_notes'] ?? [];
        $notes[] = [
            'text' => $noteText,
            'timestamp' => date('c'),
            'author' => $user->name ?? $user->email
        ];
        $metadata['_notes'] = $notes;

        $lead->metadata = $metadata;
        $lead->save();

        $response->getBody()->write(json_encode(['message' => 'Note added', 'metadata' => $metadata]));
        return $response->withHeader('Content-Type', 'application/json');
    }

    public function updateAppointment(Request $request, Response $response, $args)
    {
        $leadId = $args['id'];
        $user = $request->getAttribute('user');

        if (!$user) {
            $response->getBody()->write(json_encode(['error' => 'Unauthorized']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(401);
        }

        $lead = Lead::with('page')->find($leadId);
        if (!$lead) {
            $response->getBody()->write(json_encode(['error' => 'Lead not found']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
        }

        if ($user->role !== 'admin' && $user->company_id) {
            if (!$lead->page || $lead->page->company_id !== $user->company_id) {
                $response->getBody()->write(json_encode(['error' => 'Forbidden']));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
            }
        }

        $data = json_decode($request->getBody()->getContents(), true);
        $date = trim($data['date'] ?? '');
        $time = trim($data['time'] ?? '');

        if (empty($date)) {
            $response->getBody()->write(json_encode(['error' => 'La data è obbligatoria']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        $metadata = $lead->metadata ?? [];
        $metadata['_appointment'] = [
            'date' => $date,
            'time' => $time,
            'notes' => trim($data['notes'] ?? ''),
            'set_by' => $user->name ?? $user->email,
            'set_at' => date('c')
        ];

        $lead->metadata = $metadata;
        $lead->save();

        $response->getBody()->write(json_encode(['message' => 'Appuntamento salvato', 'metadata' => $metadata]));
        return $response->withHeader('Content-Type', 'application/json');
    }

    public function delete(Request $request, Response $response, $args)
    {
        $leadId = $args['id'];
        $user = $request->getAttribute('user');

        if (!$user) {
            $response->getBody()->write(json_encode(['error' => 'Unauthorized']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(401);
        }

        $lead = Lead::with('page')->find($leadId);
        if (!$lead) {
            $response->getBody()->write(json_encode(['error' => 'Lead not found']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
        }

        // Check permissions: admin can delete all, company can delete only their leads
        if ($user->role !== 'admin' && $user->company_id) {
            if (!$lead->page || $lead->page->company_id !== $user->company_id) {
                $response->getBody()->write(json_encode(['error' => 'Forbidden']));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
            }
        }

        $lead->delete();

        $response->getBody()->write(json_encode(['message' => 'Lead deleted successfully']));
        return $response->withHeader('Content-Type', 'application/json');
    }

    public function store(Request $request, Response $response)
    {
        $data = json_decode($request->getBody()->getContents(), true);

        // Validate email
        if (empty($data['email']) || !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $response->getBody()->write(json_encode(['error' => 'Valid email is required']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        // Get page and verify reCAPTCHA if enabled
        if (!empty($data['page_id'])) {
            $page = Page::find($data['page_id']);
            if ($page) {
                // Verify reCAPTCHA if enabled
                if ($page->recaptcha_settings &&
                    isset($page->recaptcha_settings['enabled']) &&
                    $page->recaptcha_settings['enabled'] === true) {

                    // Check if reCAPTCHA token is present
                    if (empty($data['recaptcha_token'])) {
                        $response->getBody()->write(json_encode(['error' => 'reCAPTCHA verification is required']));
                        return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                    }

                    // Verify reCAPTCHA token
                    $secretKey = $page->recaptcha_settings['secret_key'] ?? '';
                    if (empty($secretKey)) {
                        $response->getBody()->write(json_encode(['error' => 'reCAPTCHA configuration error']));
                        return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
                    }

                    $recaptchaValid = $this->verifyRecaptcha($data['recaptcha_token'], $secretKey);
                    if (!$recaptchaValid) {
                        $response->getBody()->write(json_encode(['error' => 'reCAPTCHA verification failed. Please try again.']));
                        return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                    }
                }
            }
        }

        // Campi standard mappati a colonne dedicate
        $standardKeys = ['page_id', 'name', 'email', 'phone', 'message', 'recaptcha_token'];

        // Tutti i campi extra (campi custom del form avanzato) vanno in metadata
        $metadata = [];
        foreach ($data as $key => $value) {
            if (!in_array($key, $standardKeys)) {
                $metadata[$key] = $value;
            }
        }

        // Stesso modulo inviato di nuovo (su Android "indietro" dalla thank-you ripropone il
        // form compilato): si risponde come per il primo invio, senza un secondo lead né email
        $duplicate = $this->recentDuplicate($data, $metadata);
        if ($duplicate) {
            PublicationEvents::leadDuplicate($duplicate, Page::find($duplicate->page_id));
            $response->getBody()->write(json_encode([
                'message' => 'Lead saved successfully',
                'lead' => $duplicate
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(201);
        }

        // Sito da cui è stato inviato il form (header del browser: funziona anche
        // con i renderer già installati). Non blocca mai il salvataggio.
        $originHost = null;
        $domainId = null;
        try {
            $originHost = $this->originHost($request);
            if ($originHost && !empty($data['page_id'])) {
                $domainId = $this->matchDomain($originHost, Page::find($data['page_id']));
            }
        } catch (\Throwable $e) {
            error_log("LeadController: Errore riconoscimento dominio {$originHost}: " . $e->getMessage());
        }

        if ($this->tooManyLeads($request, $data, $originHost)) {
            $response->getBody()->write(json_encode(['error' => self::RATE_LIMIT_MESSAGE]));
            return $response->withHeader('Content-Type', 'application/json')
                ->withHeader('Retry-After', (string) (self::RATE_LIMIT_MINUTES * 60))
                ->withStatus(429);
        }

        // Create lead
        $lead = Lead::create([
            'page_id' => $data['page_id'] ?? null,
            'name' => $data['name'] ?? null,
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'message' => $data['message'] ?? null,
            'metadata' => $metadata,
            'origin_host' => $originHost,
            'domain_id' => $domainId
        ]);

        // Invia notifica email (non bloccante)
        $page = null;
        $notification = 'no_page';
        try {
            if (empty($lead->page_id)) {
                error_log("LeadController: Lead #{$lead->id} non ha page_id, skip notifica email");
            } else {
                $page = Page::with('user', 'company')->find($lead->page_id);

                if (!$page) {
                    error_log("LeadController: Pagina #{$lead->page_id} non trovata per lead #{$lead->id}");
                } elseif (empty($page->notification_settings)) {
                    $notification = 'not_configured';
                    error_log("LeadController: Notifiche non configurate per pagina #{$page->id} (slug: {$page->slug})");
                } elseif (empty($page->notification_settings['enabled'])) {
                    $notification = 'disabled';
                    error_log("LeadController: Notifiche disabilitate per pagina #{$page->id} (slug: {$page->slug})");
                } else {
                    error_log("LeadController: Invio notifica email per lead #{$lead->id} pagina #{$page->id} (slug: {$page->slug})");
                    $emailService = new EmailService();
                    $result = $emailService->sendLeadNotification($lead, $page);
                    $notification = $result ? 'sent' : 'failed';

                    if ($result) {
                        error_log("LeadController: Email notifica lead #{$lead->id} inviata con successo");
                    } else {
                        error_log("LeadController: Email notifica lead #{$lead->id} FALLITA (controlla log EmailService)");
                    }

                    // Email di cortesia al cliente
                    $emailService->sendLeadConfirmation($lead, $page);
                }
            }
        } catch (\Exception $e) {
            // Log errore ma non bloccare risposta
            error_log("LeadController: Errore invio email notifica lead #{$lead->id}: " . $e->getMessage());
            error_log("LeadController: Stack trace: " . $e->getTraceAsString());
            $notification = 'error';
        }
        PublicationEvents::leadReceived($lead, $page ?: null, $notification);

        $response->getBody()->write(json_encode([
            'message' => 'Lead saved successfully',
            'lead' => $lead
        ]));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(201);
    }

    /**
     * Lead identico (pagina, nome, email, telefono, messaggio e campi extra) ricevuto
     * negli ultimi DUPLICATE_WINDOW_MINUTES minuti, se c'è.
     */
    private function recentDuplicate(array $data, array $metadata): ?Lead
    {
        if (empty($data['page_id'])) {
            return null;
        }

        $candidates = Lead::where('page_id', $data['page_id'])
            ->where('email', $data['email'])
            ->where('created_at', '>=', date('Y-m-d H:i:s', time() - self::DUPLICATE_WINDOW_MINUTES * 60))
            ->orderByDesc('id')
            ->get();

        foreach ($candidates as $lead) {
            // == sugli array: stesse coppie chiave/valore in qualunque ordine (il JSON di MySQL riordina)
            if ($lead->name === ($data['name'] ?? null)
                && $lead->phone === ($data['phone'] ?? null)
                && $lead->message === ($data['message'] ?? null)
                && ($lead->metadata ?? []) == $metadata) {
                return $lead;
            }
        }
        return null;
    }

    /**
     * Troppi lead dallo stesso IP sulla stessa pagina negli ultimi RATE_LIMIT_MINUTES minuti.
     *
     * Conta le voci "lead ricevuto" del registro attività (hanno IP e pagina): niente tabella
     * apposta. I doppi ignorati e gli invii rifiutati non contano. Escluse le prove
     * dall'anteprima dell'app. Se il conteggio non riesce il lead passa: non si perde mai
     * un contatto per un errore del controllo.
     */
    private function tooManyLeads(Request $request, array $data, ?string $originHost): bool
    {
        $ip = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '');
        if ($ip === '' || empty($data['page_id']) || !is_numeric($data['page_id'])
            || ($originHost !== null && Hostname::isAppHost($originHost))) {
            return false;
        }

        try {
            $count = Capsule::table('audit_logs')
                ->where('category', Auditor::SYSTEM)
                ->where('created_at', '>=', date('Y-m-d H:i:s', time() - self::RATE_LIMIT_MINUTES * 60))
                ->where('action', 'lead.received')
                ->where('page_id', (int) $data['page_id'])
                ->where('ip', $ip)
                ->count();
            return $count >= self::RATE_LIMIT_LEADS;
        } catch (\Throwable $e) {
            error_log('LeadController: limite degli invii non verificato: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Host da cui arriva il form: Origin, oppure Referer se il browser non l'ha inviato.
     * L'anteprima dell'applicazione (anche localhost) viene registrata così com'è.
     */
    private function originHost(Request $request): ?string
    {
        foreach (['Origin', 'Referer'] as $header) {
            $value = $request->getHeaderLine($header);
            if ($value === '' || $value === 'null') {
                continue;
            }
            if (Hostname::isAppHost($value)) {
                return Hostname::normalize($value) ?? parse_url($value, PHP_URL_HOST) ?: null;
            }
            $host = Hostname::normalize($value);
            if ($host !== null) {
                return $host;
            }
        }
        return null;
    }

    /**
     * Dominio in anagrafica corrispondente all'host: prima tra quelli associati
     * alla pagina, poi tra quelli dello stesso proprietario della pagina.
     */
    private function matchDomain(string $host, ?Page $page): ?int
    {
        if (!$page) {
            return null;
        }
        $domain = $page->domains()->where('hostname', $host)->first();
        if (!$domain) {
            $domain = Domain::where('hostname', $host)->get()
                ->first(fn($candidate) => $candidate->sameOwnerAs($page));
        }
        return $domain ? $domain->id : null;
    }

    /**
     * Verify reCAPTCHA token with Google API
     */
    private function verifyRecaptcha($token, $secretKey)
    {
        $url = 'https://www.google.com/recaptcha/api/siteverify';
        $data = [
            'secret' => $secretKey,
            'response' => $token
        ];

        $options = [
            'http' => [
                'header'  => "Content-type: application/x-www-form-urlencoded\r\n",
                'method'  => 'POST',
                'content' => http_build_query($data)
            ]
        ];

        $context  = stream_context_create($options);
        $result = @file_get_contents($url, false, $context);

        if ($result === false) {
            return false;
        }

        $responseData = json_decode($result, true);
        return isset($responseData['success']) && $responseData['success'] === true;
    }
}
