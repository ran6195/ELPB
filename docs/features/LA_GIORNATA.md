# La giornata

Scheda del pannello admin (solo ruolo `admin`, controllato dal server: gli altri ruoli
ricevono 403) che riassume cosa è successo da mezzanotte, ora italiana, ad adesso.
I dati si calcolano a ogni apertura e con «Aggiorna»: niente aggiornamento automatico,
cache o attività pianificate.

Rotta: `GET /api/admin/day` (`DayController`).

## Sessioni (`user_sessions`)

L'app non ha sessioni sul server: si entra con un token JWT che il browser tiene in
localStorage e che non si rinnova. **Una sessione è un token.**

| Campo | Note |
|---|---|
| `token_hash` | SHA-256 del token, indice univoco (il token non viene salvato) |
| `user_id`, `user_name`, `user_role` | senza FK: nome e ruolo copiati |
| `started_at`, `last_activity_at` | indicizzati |
| `ended_at` | impostato da «Esci» (`POST /api/auth/logout`) |
| `expires_at` | scadenza del token (12 ore, 30 giorni con «Ricordami», 7 giorni senza il campo) |
| `remember` | 1 «Ricordami», 0 senza, NULL campo assente o sessione ripresa |
| `resumed` | 1 = token già in uso prima del tracciamento |
| `ip`, `user_agent` | user agent troncato a 250 caratteri |

`App\Services\SessionTracker`:
- **login** (`AuthController::login`): crea la riga;
- **ogni richiesta autenticata** (`AuthMiddleware`, e `StatsAccessMiddleware` con il token di
  un utente): un solo `INSERT … ON DUPLICATE KEY UPDATE`, senza letture, che sposta
  `last_activity_at` solo se è passato almeno un minuto e la sessione non è chiusa. Se la
  riga non c'è la crea con `resumed = 1`;
- **«Esci»**: imposta `ended_at` e `last_activity_at`. Dopo l'uscita il token (ancora
  valido in un'altra scheda) non riapre la sessione.

Ogni errore va solo in `error_log`, anche senza tabella (lo verifica un test).

**Segnale di presenza**: con una schermata dell'app aperta e la finestra visibile il frontend
chiama `GET /api/auth/ping` ogni 2 minuti (`composables/usePresence.js`, non sulle landing),
esclusa dal registro attività.

## Stati

- **App aperta**: ultima attività negli ultimi 5 minuti (`DayController::APP_OPEN_MINUTES`);
- **Aperta, inattiva**: nessuna attività recente, token non scaduto;
- **Uscito**: `ended_at` valorizzato;
- **Scaduta**: token scaduto; la sessione finisce all'ultima attività.

Durata = da `started_at` (da mezzanotte se iniziata ieri) a `ended_at` o all'ultima attività.
Entrano le sessioni con ultima attività da mezzanotte. Il tempo di una persona è l'unione dei
periodi delle sue sessioni (due browser insieme non contano doppio).

## Operazioni

Dal registro attività (`audit_logs`), canale `api`, con utente:
- **operazioni**: voci di categoria `action` (richieste non GET) riuscite, esclusi accesso e
  uscita; gli autosalvataggi dell'editor sono già uniti a una voce ogni 10 minuti;
- **consultazioni**: voci di categoria `view` (GET), contate a parte;
- escluse le voci senza utente (moduli dai siti) e gli script.

Nella tabella per persona entra anche chi ha voci nel registro ma nessuna sessione (entrato
prima del rilascio: «non tracciata»).

## Lead di oggi

Lead arrivati da mezzanotte per azienda e pagina, con i siti di provenienza. A parte: prove
dall'anteprima dell'app (non contano nel totale), doppioni ignorati (`lead.duplicate`) e
invii bloccati per troppi tentativi (`POST /api/leads` con esito `throttled`). Nessun dato
dei visitatori, solo conteggi.

## Installazione

Eseguire `backend/database/sql/sessioni_utenti.sql` (phpMyAdmin) o la migration
`create_user_sessions_table.php`. L'ordine rispetto al caricamento dei file non conta.
