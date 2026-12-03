<?php
/**
 * Migration: sessioni degli utenti (pagina "La giornata" del pannello admin)
 *
 * user_sessions: una riga per token di accesso (il login crea il token, "Esci" chiude
 * la riga). Senza FK verso users: nome e ruolo sono copiati, la riga resta leggibile
 * anche se l'utente viene eliminato.
 *
 * Usage: php backend/database/migrations/create_user_sessions_table.php
 * Equivalente SQL per phpMyAdmin: backend/database/sql/sessioni_utenti.sql
 *
 * @created 2026-12-03
 */

require __DIR__ . '/../../vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/../..');
$dotenv->load();

require __DIR__ . '/../../config/database.php';

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

echo "Creazione tabella user_sessions...\n";

try {
    if (!Capsule::schema()->hasTable('user_sessions')) {
        Capsule::schema()->create('user_sessions', function (Blueprint $table) {
            $table->id();
            $table->char('token_hash', 64)->unique();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('user_name', 255)->nullable();
            $table->string('user_role', 20)->nullable();
            $table->dateTime('started_at')->index();
            $table->dateTime('last_activity_at')->index();
            $table->dateTime('ended_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->boolean('remember')->nullable();
            $table->boolean('resumed')->default(false);
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 250)->nullable();
        });
        echo "✓ Tabella user_sessions creata\n";
    } else {
        echo "⊘ Tabella user_sessions già esistente\n";
    }

    echo "\n✅ Migration completata\n";
} catch (\Exception $e) {
    echo "\n❌ Errore: " . $e->getMessage() . "\n";
    exit(1);
}
