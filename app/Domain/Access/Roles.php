<?php

declare(strict_types=1);

namespace App\Domain\Access;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Ruoli e permessi del back-office. È dato di configurazione, non logica sparsa.
 *
 * Tre livelli di accesso:
 *  - `super_admin`: solo la titolare del portale. Vede e modifica tutto, compresi utenti, impostazioni di sistema e log
 *    di audit. Gli altri ruoli non lo vedono (vedi HidesSuperAdmins). Si crea SOLO da riga di comando
 *    (`lamess:superadmin`) o dall'installazione guidata iniziale, mai dal pannello.
 *  - `admin`: l'amministratore del cliente. Il ruolo non ha permessi propri: ogni capacità è un permesso concesso
 *    utente per utente dal super_admin (pagina Utenti), a partire da un profilo preimpostato. Non vede né tocca
 *    il super_admin e non ha mai accesso a utenti, impostazioni di sistema e log (SYSTEM_ONLY).
 *  - `consultant` / `customer`: portale pubblico, nessun accesso al back-office.
 *
 * I ruoli di dettaglio di MATRIX (admin_network, admin_finance, …) restano validi per compatibilità e come
 * profili preimpostati dell'admin. Per cambiarli si modifica qui e si lancia `php artisan lamess:ruoli`.
 *
 * Ogni permesso «gestire» richiede il corrispondente «vedere» (PermissionCatalog) e la MATRIX è già chiusa rispetto a
 * questa regola (lo verifica un test). Descrizioni, aree e permessi sensibili stanno in PermissionCatalog.
 * Oltre ai profili qui sotto, il super_admin crea profili personalizzati dal pannello (AccessProfiles).
 */
final class Roles
{
    public const SUPER_ADMIN = 'super_admin';

    public const ADMIN = 'admin';

    /** Prefisso dei profili personalizzati: sono ruoli spatie usati solo come modelli, mai assegnati a un utente. */
    public const PROFILE_PREFIX = 'profilo:';

    /**
     * Capacità riservate al super_admin: non si concedono a nessun altro, nemmeno come permesso singolo.
     * Utenti, impostazioni di sistema e log di audit si autorizzano controllando il RUOLO, non un permesso.
     */
    public const SYSTEM_ONLY = ['users.manage'];

    /** Permessi: area.azione */
    public const PERMISSIONS = [
        'kpi.view' => 'Vedere la dashboard KPI',
        'network.view' => 'Vedere incaricati, clienti e rete',
        'network.manage' => 'Creare/cessare incaricati, approvare contratti IVD',
        'network.create' => 'Creare ed eliminare incaricati e clienti (include modificare)',
        'network.restructure' => 'Spostare rami, cambiare sponsor, riassegnare clienti, forzare qualifiche',
        'kyc.view' => 'Vedere i documenti KYC (sola lettura)',
        'kyc.manage' => 'Verificare i documenti KYC',
        'kyc.create' => 'Creare ed eliminare documenti KYC (include modificare)',
        'fees.view' => 'Vedere i canoni annuali (sola lettura)',
        'fees.manage' => 'Gestire i canoni annuali',
        'fees.create' => 'Creare ed eliminare canoni annuali (include modificare)',
        'periods.view' => 'Vedere periodi, calcoli e movimenti PV',
        'periods.manage' => 'Aprire/calcolare/chiudere periodi, registrare movimenti PV',
        'periods.create' => 'Creare ed eliminare periodi e movimenti PV (include modificare)',
        'plan.view' => 'Vedere le versioni del piano compensi',
        'plan.manage' => 'Creare versioni del piano compensi e chiederne la pubblicazione',
        'plan.compare' => 'Vedere il confronto tra qualifica precedente e qualifica del nuovo piano',
        'plan.approve' => 'Approvare o rifiutare la pubblicazione di una versione del piano (secondo amministratore)',
        'orders.view' => 'Vedere ordini, fatture e note di credito',
        'orders.manage' => 'Confermare pagamenti, spedire, annullare e rendere ordini; reinviare fatture',
        'orders.create' => 'Creare ed eliminare ordini e fatture (include modificare)',
        'catalog.view' => 'Vedere prodotti, categorie, sconti, bundle e tariffe di spedizione (sola lettura)',
        'catalog.manage' => 'Gestire prodotti, categorie, sconti, bundle, kit e tariffe di spedizione',
        'catalog.create' => 'Creare ed eliminare prodotti e listino (include modificare)',
        'payouts.view' => 'Vedere liquidazioni, pagamenti e statini; esportare per la contabilità',
        'payouts.manage' => 'Preparare, segnare come pagati e annullare i pagamenti',
        'payouts.create' => 'Creare ed eliminare pagamenti (include modificare)',
        'wallet.view' => 'Vedere i movimenti della Tasca',
        'wallet.manage' => 'Correggere la Tasca (rettifica manuale)',
        'withdrawals.view' => 'Vedere i prelievi su richiesta',
        'withdrawals.manage' => 'Approvare, rifiutare e segnare come pagati i prelievi',
        'contests.view' => 'Vedere contest e premi',
        'contests.manage' => 'Gestire i contest e confermare i premi',
        'contests.create' => 'Creare ed eliminare contest (include modificare)',
        'transfers.manage' => 'Gestire i bonifici in sospeso a fine mese',
        'lamesspoint.view' => 'Vedere i Lamèss Point e le richieste',
        'lamesspoint.manage' => 'Gestire i Lamèss Point e le richieste',
        'lamesspoint.create' => 'Creare ed eliminare Lamèss Point (include modificare)',
        'support.view' => 'Vedere ticket e reclami',
        'support.manage' => 'Rispondere e chiudere ticket, decidere i reclami sugli estratti conto',
        'support.create' => 'Creare ed eliminare ticket (include modificare)',
        'compliance.view' => 'Vedere casi di conformità, sanzioni e materiali da approvare',
        'compliance.manage' => 'Aprire casi, applicare e revocare sanzioni (sospensione e blocco compensi), approvare materiali',
        'compliance.create' => 'Creare ed eliminare casi di conformità (include modificare)',
        'content.view' => 'Vedere novità, materiali scaricabili ed eventi (sola lettura)',
        'content.manage' => 'Gestire novità, materiali scaricabili ed eventi',
        'content.create' => 'Creare ed eliminare contenuti (include modificare)',
        'features.manage' => 'Accendere e spegnere funzionalità e viste (pagina «Funzionalità e viste»)',
        'users.manage' => 'Gestire utenti e ruoli del back-office',
    ];

    /** @var array<string, list<string>> */
    public const MATRIX = [
        'admin_network' => ['kpi.view', 'network.view', 'network.manage', 'network.create', 'kyc.view', 'kyc.manage', 'kyc.create', 'periods.view', 'orders.view', 'compliance.view', 'compliance.manage', 'compliance.create'],
        'admin_finance' => ['kpi.view', 'network.view', 'fees.view', 'fees.manage', 'fees.create', 'periods.view', 'periods.manage', 'periods.create', 'orders.view', 'orders.manage', 'orders.create', 'catalog.view', 'catalog.manage', 'catalog.create', 'payouts.view', 'payouts.manage', 'payouts.create', 'support.view', 'support.manage', 'support.create', 'content.view', 'content.manage', 'content.create'],
        'admin_compplan' => ['kpi.view', 'network.view', 'periods.view', 'plan.view', 'plan.manage', 'plan.compare', 'plan.approve'],
        'support' => ['network.view', 'kyc.view', 'kyc.manage', 'kyc.create', 'orders.view', 'support.view', 'support.manage', 'support.create', 'content.view', 'content.manage', 'content.create', 'compliance.view'],
        'board' => ['kpi.view', 'network.view', 'periods.view', 'plan.view', 'orders.view', 'payouts.view', 'support.view', 'compliance.view'],
    ];

    /** Ruoli del portale pubblico (nessun accesso al back-office). */
    public const PORTAL_ROLES = ['consultant', 'customer'];

    /** Etichette dei profili preimpostati dell'admin (la chiave è il profilo; 'completo' = tutto il concedibile). */
    public const PRESET_LABELS = [
        'completo' => 'Amministratore completo (tutto tranne il sistema)',
        'admin_network' => 'Rete e anagrafiche',
        'admin_finance' => 'Finanza e ordini',
        'admin_compplan' => 'Piano compensi',
        'support' => 'Assistenza',
        'board' => 'Sola lettura (direzione)',
    ];

    /** @return list<string> ruoli che possono entrare nel back-office */
    public static function backoffice(): array
    {
        return [self::SUPER_ADMIN, self::ADMIN, ...array_keys(self::MATRIX)];
    }

    /** @return list<string> permessi che il super_admin può concedere a un admin */
    public static function grantable(): array
    {
        return array_values(array_diff(array_keys(self::PERMISSIONS), self::SYSTEM_ONLY));
    }

    /** @return list<string> permessi di un profilo preimpostato ('completo' o un ruolo di MATRIX) */
    public static function preset(string $name): array
    {
        if ($name === 'completo') {
            return self::grantable();
        }

        return array_values(array_intersect(self::MATRIX[$name] ?? [], self::grantable()));
    }

    /** Crea/aggiorna ruoli e permessi in modo idempotente. */
    public static function sync(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (array_keys(self::PERMISSIONS) as $p) {
            Permission::findOrCreate($p, 'web');
        }
        Role::findOrCreate(self::SUPER_ADMIN, 'web');
        // l'admin non ha permessi di ruolo: li concede il super_admin utente per utente (non si toccano qui)
        Role::findOrCreate(self::ADMIN, 'web');
        foreach (self::MATRIX as $role => $perms) {
            Role::findOrCreate($role, 'web')->syncPermissions($perms);
        }
        foreach (self::PORTAL_ROLES as $role) {
            Role::findOrCreate($role, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
