<?php

/**
 * Rotte dell'API. Incluso da bootstrap/app.php, dove $app è già creata.
 */

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use App\Middleware\AuthMiddleware;
use App\Middleware\StatsAccessMiddleware;

// Routes
$app->get('/', function (Request $request, Response $response) {
    $response->getBody()->write(json_encode(['message' => 'Landing Page Builder API - Authentication Enabled']));
    return $response->withHeader('Content-Type', 'application/json');
});

// ===== AUTH ROUTES (pubbliche) =====
$app->post('/api/auth/login', '\App\Controllers\AuthController:login');
// Creazione utenti: solo admin (dal pannello admin). La registrazione pubblica è chiusa.
$app->post('/api/auth/register', '\App\Controllers\AuthController:register')->add(AuthMiddleware::class);

// ===== PROTECTED ROUTES (richiedono autenticazione) =====
// Auth routes protette
$app->get('/api/auth/me', '\App\Controllers\AuthController:me')->add(AuthMiddleware::class);
$app->post('/api/auth/logout', '\App\Controllers\AuthController:logout')->add(AuthMiddleware::class);
$app->get('/api/auth/ping', '\App\Controllers\AuthController:ping')->add(AuthMiddleware::class); // presenza, ogni 2 minuti
$app->get('/api/auth/companies', '\App\Controllers\AuthController:getCompanies')->add(AuthMiddleware::class);
$app->get('/api/auth/users', '\App\Controllers\AuthController:getUsers')->add(AuthMiddleware::class);

// Admin routes (solo admin)
$app->post('/api/admin/companies', '\App\Controllers\AuthController:createCompany')->add(AuthMiddleware::class);
$app->delete('/api/admin/companies/{id}', '\App\Controllers\AuthController:deleteCompany')->add(AuthMiddleware::class);
$app->put('/api/admin/users/{id}', '\App\Controllers\AuthController:updateUser')->add(AuthMiddleware::class);
$app->delete('/api/admin/users/{id}', '\App\Controllers\AuthController:deleteUser')->add(AuthMiddleware::class);

// Registro attività (solo admin). Le rotte fisse prima di eventuali {id}
$app->get('/api/admin/audit-logs/export', '\App\Controllers\AuditLogController:export')->add(AuthMiddleware::class);
$app->get('/api/admin/audit-logs/new', '\App\Controllers\AuditLogController:newer')->add(AuthMiddleware::class);
$app->get('/api/admin/audit-logs', '\App\Controllers\AuditLogController:index')->add(AuthMiddleware::class);

// Storico della pubblicazione pagina per pagina (solo admin)
$app->get('/api/admin/publications', '\App\Controllers\PublicationController:index')->add(AuthMiddleware::class);

// La giornata: accessi, sessioni, operazioni e lead da mezzanotte (solo admin)
$app->get('/api/admin/day', '\App\Controllers\DayController:index')->add(AuthMiddleware::class);

// Company routes (solo company manager)
$app->post('/api/company/users', '\App\Controllers\AuthController:createUserInCompany')->add(AuthMiddleware::class);
$app->delete('/api/company/users/{id}', '\App\Controllers\AuthController:deleteUserFromCompany')->add(AuthMiddleware::class);
$app->get('/api/company/users-with-pages', '\App\Controllers\AuthController:getUsersWithPagesCount')->add(AuthMiddleware::class);
$app->put('/api/company/pages/{id}/reassign', '\App\Controllers\PageController:reassignPage')->add(AuthMiddleware::class);

// Pages routes (tutte protette)
$app->get('/api/pages', '\App\Controllers\PageController:index')->add(AuthMiddleware::class);
$app->get('/api/pages/archived', '\App\Controllers\PageController:archived')->add(AuthMiddleware::class);
$app->get('/api/pages/{id}', '\App\Controllers\PageController:show')->add(AuthMiddleware::class);
$app->post('/api/pages', '\App\Controllers\PageController:store')->add(AuthMiddleware::class);
$app->post('/api/pages/{id}/duplicate', '\App\Controllers\PageController:duplicate')->add(AuthMiddleware::class);
$app->post('/api/pages/{id}/restore', '\App\Controllers\PageController:restore')->add(AuthMiddleware::class);
$app->post('/api/pages/check-slug', '\App\Controllers\PageController:checkSlug')->add(AuthMiddleware::class);
$app->delete('/api/pages/{id}/force', '\App\Controllers\PageController:forceDelete')->add(AuthMiddleware::class);
$app->get('/api/pages/{id}/export', '\App\Controllers\PageController:export')->add(AuthMiddleware::class);
$app->post('/api/pages/import', '\App\Controllers\PageController:import')->add(AuthMiddleware::class);
$app->put('/api/pages/{id}/legal-info', '\App\Controllers\PageController:updateLegalInfo')->add(AuthMiddleware::class);
$app->post('/api/pages/{id}/legal-info', '\App\Controllers\PageController:updateLegalInfo')->add(AuthMiddleware::class); // POST alternativo per compatibilità Apache
$app->put('/api/pages/{id}/notification-settings', '\App\Controllers\PageController:updateNotificationSettings')->add(AuthMiddleware::class);
$app->post('/api/pages/{id}/notification-settings', '\App\Controllers\PageController:updateNotificationSettings')->add(AuthMiddleware::class); // POST alternativo per compatibilità Apache
$app->put('/api/pages/{id}/domains', '\App\Controllers\PageController:updateDomains')->add(AuthMiddleware::class);
$app->post('/api/pages/{id}/domains', '\App\Controllers\PageController:updateDomains')->add(AuthMiddleware::class); // POST alternativo per compatibilità Apache
$app->get('/api/pages/{id}/domain-suggestions', '\App\Controllers\PageController:domainSuggestions')->add(AuthMiddleware::class);
$app->get('/api/pages/{id}/renderers', '\App\Controllers\TrackController:pageRenderers')->add(AuthMiddleware::class);
$app->get('/api/renderers', '\App\Controllers\TrackController:index')->add(AuthMiddleware::class);
$app->get('/api/renderers/new', '\App\Controllers\TrackController:newer')->add(AuthMiddleware::class); // diretta della scheda Renderer
$app->put('/api/pages/{id}', '\App\Controllers\PageController:update')->add(AuthMiddleware::class);
$app->delete('/api/pages/{id}', '\App\Controllers\PageController:delete')->add(AuthMiddleware::class);

// Upload routes (protette)
$app->post('/api/upload/image', '\App\Controllers\UploadController:uploadImage')->add(AuthMiddleware::class);
$app->post('/api/upload/video', '\App\Controllers\UploadController:uploadVideo')->add(AuthMiddleware::class);

// Media library routes (protette, visibilità per azienda)
$app->get('/api/media', '\App\Controllers\MediaController:index')->add(AuthMiddleware::class);
$app->post('/api/media/move', '\App\Controllers\MediaController:move')->add(AuthMiddleware::class);
$app->post('/api/media', '\App\Controllers\MediaController:store')->add(AuthMiddleware::class);
$app->get('/api/media/{id}', '\App\Controllers\MediaController:show')->add(AuthMiddleware::class);
$app->put('/api/media/{id}', '\App\Controllers\MediaController:update')->add(AuthMiddleware::class);
$app->post('/api/media/{id}', '\App\Controllers\MediaController:update')->add(AuthMiddleware::class); // POST alternativo per compatibilità Apache
$app->get('/api/media/{id}/usage', '\App\Controllers\MediaController:usage')->add(AuthMiddleware::class);
$app->get('/api/media/{id}/file', '\App\Controllers\MediaController:file')->add(AuthMiddleware::class);
$app->post('/api/media/{id}/versions', '\App\Controllers\MediaController:storeVersion')->add(AuthMiddleware::class);
$app->post('/api/media/{id}/restore', '\App\Controllers\MediaController:restore')->add(AuthMiddleware::class);
$app->delete('/api/media/{id}/force', '\App\Controllers\MediaController:forceDelete')->add(AuthMiddleware::class);
$app->delete('/api/media/{id}', '\App\Controllers\MediaController:delete')->add(AuthMiddleware::class);

// Cartelle della libreria media (solo logiche: i file non si spostano su disco)
$app->get('/api/media-folders', '\App\Controllers\MediaFolderController:index')->add(AuthMiddleware::class);
$app->post('/api/media-folders', '\App\Controllers\MediaFolderController:store')->add(AuthMiddleware::class);
$app->put('/api/media-folders/{id}', '\App\Controllers\MediaFolderController:update')->add(AuthMiddleware::class);
$app->post('/api/media-folders/{id}', '\App\Controllers\MediaFolderController:update')->add(AuthMiddleware::class); // POST alternativo per compatibilità Apache
$app->delete('/api/media-folders/{id}', '\App\Controllers\MediaFolderController:delete')->add(AuthMiddleware::class);

// Domini dei clienti su cui sono pubblicate le LP (gestione: admin e responsabile aziendale)
$app->get('/api/domains', '\App\Controllers\DomainController:index')->add(AuthMiddleware::class);
$app->post('/api/domains', '\App\Controllers\DomainController:store')->add(AuthMiddleware::class);
$app->put('/api/domains/{id}', '\App\Controllers\DomainController:update')->add(AuthMiddleware::class);
$app->post('/api/domains/{id}', '\App\Controllers\DomainController:update')->add(AuthMiddleware::class); // POST alternativo per compatibilità Apache
$app->delete('/api/domains/{id}', '\App\Controllers\DomainController:delete')->add(AuthMiddleware::class);

// Guida alla pubblicazione e download del renderer: file statici del frontend,
// queste rotte servono solo al registro attività
$app->get('/api/guides/publishing', '\App\Controllers\GuideController:view')->add(AuthMiddleware::class);
$app->post('/api/guides/publishing/downloads', '\App\Controllers\GuideController:logGuideDownload')->add(AuthMiddleware::class);
$app->post('/api/renderer/downloads', '\App\Controllers\GuideController:logRendererDownload')->add(AuthMiddleware::class);

// Leads routes (protette - solo per admin)
$app->get('/api/leads', '\App\Controllers\LeadController:index')->add(AuthMiddleware::class);
// calendar prima di {id}: le rotte fisse vanno registrate prima di quelle con parametri
$app->get('/api/leads/calendar', '\App\Controllers\LeadController:calendarView')->add(AuthMiddleware::class); // solo per il registro attività
$app->get('/api/leads/{id}', '\App\Controllers\LeadController:show')->add(AuthMiddleware::class);
$app->post('/api/leads/exports', '\App\Controllers\LeadController:logExport')->add(AuthMiddleware::class); // export CSV fatto nel browser
$app->delete('/api/leads/{id}', '\App\Controllers\LeadController:delete')->add(AuthMiddleware::class);
$app->post('/api/leads/{id}/notes', '\App\Controllers\LeadController:addNote')->add(AuthMiddleware::class);
$app->put('/api/leads/{id}/appointment', '\App\Controllers\LeadController:updateAppointment')->add(AuthMiddleware::class);

// Statistiche aggregate per Grafana: chiave in sola lettura STATS_API_KEY, non un utente
$app->group('/api/stats', function ($group) {
    $group->get('/summary', '\App\Controllers\StatsController:summary');
    $group->get('/leads', '\App\Controllers\StatsController:leads');
    $group->get('/views', '\App\Controllers\StatsController:views');
    $group->get('/conversion', '\App\Controllers\StatsController:conversion');
})->add(StatsAccessMiddleware::class);

// ===== PUBLIC ROUTES (accessibili senza auth) =====
// Public page route (by slug) - Le LP pubblicate devono essere visibili a tutti
$app->get('/api/page/{slug}', '\App\Controllers\PageController:showBySlug');

// Leads routes - Form submission pubblica
$app->post('/api/leads', '\App\Controllers\LeadController:store');
$app->post('/api/track/view', '\App\Controllers\TrackController:view'); // beacon visite dei renderer v2.1
