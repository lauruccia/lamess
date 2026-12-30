<?php

declare(strict_types=1);

namespace App\Domain\Access;

/**
 * Catalogo dei permessi del back-office: aree, spiegazione di cosa sblocca ciascun permesso, permessi sensibili e
 * dipendenze («gestire» richiede «vedere»). L'elenco dei permessi resta `Roles::PERMISSIONS` (una sola fonte per le sigle e
 * le etichette): qui c'è solo ciò che serve a mostrarli e a validarli. Un test verifica che i due elenchi coincidano.
 */
final class PermissionCatalog
{
    /** Aree, nell'ordine in cui compaiono nei moduli e nella matrice. */
    public const AREAS = [
        'cruscotto' => ['label' => 'Cruscotto e statistiche', 'help' => 'Indicatori della pagina iniziale e statistiche del sito.'],
        'rete' => ['label' => 'Rete e anagrafiche', 'help' => 'Incaricati, clienti, documenti KYC e canoni.'],
        'compensi' => ['label' => 'Compensi e piano', 'help' => 'Periodi, calcoli, piano compensi, liquidazioni e pagamenti.'],
        'vendite' => ['label' => 'Vendite e catalogo', 'help' => 'Ordini, fatture, prodotti, sconti e spedizioni.'],
        'assistenza' => ['label' => 'Assistenza, conformità e contenuti', 'help' => 'Ticket, casi di conformità, novità, materiali ed eventi.'],
        'sistema' => ['label' => 'Funzioni di sistema', 'help' => 'Visibilità di funzioni e viste.'],
    ];

    /**
     * Per ogni permesso: area, cosa sblocca, se è sensibile, quali permessi richiede (`requires`) e quali permessi
     * più ampi lo comprendono già (`included_in`: vedi grantedThrough()).
     *
     * @var array<string, array{area: string, detail: string, sensitive?: bool, requires?: list<string>, included_in?: list<string>}>
     */
    public const PERMISSIONS = [
        'kpi.view' => ['area' => 'cruscotto', 'detail' => 'Cruscotto, grafici, «Statistiche sito» e «Cruscotto vendite».'],

        'network.view' => ['area' => 'rete', 'detail' => 'Elenchi Incaricati e Clienti, scheda incaricato, albero e livelli della rete, candidature, inviti, contratti, cessioni e successioni.'],
        'network.manage' => ['area' => 'rete', 'detail' => 'Crea e modifica incaricati e clienti, sospende e banna, cessa, reimposta le password, invia documenti, gestisce lettera di incarico e regolamento.', 'sensitive' => true, 'requires' => ['network.view']],
        'network.create' => ['area' => 'rete', 'detail' => 'Crea ed elimina incaricati e clienti (inviti e iscrizioni dal pannello).', 'sensitive' => true, 'requires' => ['network.manage']],
        'network.restructure' => ['area' => 'rete', 'detail' => 'Sposta rami, cambia sponsor, riassegna clienti, forza o mantiene qualifiche, segna i founder.', 'sensitive' => true, 'requires' => ['network.view']],
        'kyc.view' => ['area' => 'rete', 'detail' => 'Elenco dei documenti KYC con il loro stato.', 'requires' => ['network.view']],
        'kyc.manage' => ['area' => 'rete', 'detail' => 'Approva o rifiuta i documenti di identità e chiede i documenti mancanti.', 'sensitive' => true, 'requires' => ['kyc.view']],
        'kyc.create' => ['area' => 'rete', 'detail' => 'Carica ed elimina documenti KYC e richieste di documenti.', 'requires' => ['kyc.manage']],
        'fees.view' => ['area' => 'rete', 'detail' => 'Elenco dei canoni annuali e del loro stato.', 'requires' => ['network.view']],
        'fees.manage' => ['area' => 'rete', 'detail' => 'Registra pagamenti, rinnovi ed esenzioni del canone annuale.', 'requires' => ['fees.view']],
        'fees.create' => ['area' => 'rete', 'detail' => 'Crea ed elimina scadenze del canone annuale.', 'requires' => ['fees.manage']],

        'periods.view' => ['area' => 'compensi', 'detail' => 'Periodi, calcoli, movimenti, punti assegnati, agenti regalati e stato delle operazioni automatiche.'],
        'periods.manage' => ['area' => 'compensi', 'detail' => 'Apre, calcola e chiude i periodi; registra movimenti e assegna punti. Comprende i bonifici in sospeso.', 'sensitive' => true, 'requires' => ['periods.view']],
        'periods.create' => ['area' => 'compensi', 'detail' => 'Apre nuovi periodi e crea o elimina movimenti e punti assegnati.', 'sensitive' => true, 'requires' => ['periods.manage']],
        'plan.view' => ['area' => 'compensi', 'detail' => 'Versioni del piano compensi in sola lettura.'],
        'plan.manage' => ['area' => 'compensi', 'detail' => 'Crea le versioni del piano e chiede di pubblicarle.', 'sensitive' => true, 'requires' => ['plan.view']],
        'plan.compare' => ['area' => 'compensi', 'detail' => 'Confronto fra qualifica precedente e nuova, e simulazione degli incaricati.', 'requires' => ['plan.view']],
        'plan.approve' => ['area' => 'compensi', 'detail' => 'Approva o rifiuta la pubblicazione di una versione del piano (secondo amministratore).', 'sensitive' => true, 'requires' => ['plan.view']],
        'payouts.view' => ['area' => 'compensi', 'detail' => 'Liquidazioni, pagamenti, statini, ricevute, Bonus di Struttura e Compensi del mese. Comprende la lettura di Tasca, prelievi e contest.'],
        'payouts.manage' => ['area' => 'compensi', 'detail' => 'Prepara i pagamenti, li segna come pagati o li annulla. Comprende la gestione di Tasca, prelievi e contest.', 'sensitive' => true, 'requires' => ['payouts.view']],
        'payouts.create' => ['area' => 'compensi', 'detail' => 'Crea ed elimina liquidazioni e pagamenti non ancora eseguiti, e i contest.', 'sensitive' => true, 'requires' => ['payouts.manage']],
        'wallet.view' => ['area' => 'compensi', 'detail' => 'Pagina «Movimenti Tasca» in sola lettura.', 'included_in' => ['payouts.view', 'payouts.manage']],
        'wallet.manage' => ['area' => 'compensi', 'detail' => 'Pulsante «Rettifica manuale»: aggiunge o toglie un importo in € dalla Tasca, con motivo obbligatorio. I KY e la modifica diretta dei movimenti restano riservati.', 'sensitive' => true, 'requires' => ['wallet.view'], 'included_in' => ['payouts.manage']],
        'withdrawals.view' => ['area' => 'compensi', 'detail' => 'Pagina «Prelievi su richiesta» in sola lettura.', 'included_in' => ['payouts.view', 'payouts.manage']],
        'withdrawals.manage' => ['area' => 'compensi', 'detail' => 'Approva o rifiuta le richieste di prelievo e le segna come pagate.', 'sensitive' => true, 'requires' => ['withdrawals.view'], 'included_in' => ['payouts.manage']],
        'contests.view' => ['area' => 'compensi', 'detail' => 'Contest e bonus temporanei e premi maturati, in sola lettura.', 'included_in' => ['payouts.view', 'payouts.manage']],
        'contests.manage' => ['area' => 'compensi', 'detail' => 'Modifica i contest e conferma, annulla o paga i premi.', 'sensitive' => true, 'requires' => ['contests.view'], 'included_in' => ['payouts.manage']],
        'contests.create' => ['area' => 'compensi', 'detail' => 'Crea ed elimina i contest.', 'sensitive' => true, 'requires' => ['contests.manage'], 'included_in' => ['payouts.create']],
        'transfers.manage' => ['area' => 'compensi', 'detail' => 'Pagina «Bonifici in sospeso»: a fine mese conferma, rimanda o annulla gli ordini con bonifico non ancora arrivato.', 'sensitive' => true, 'included_in' => ['periods.manage']],

        'orders.view' => ['area' => 'vendite', 'detail' => 'Ordini, fatture, note di credito, abbonamenti e riconciliazioni.'],
        'orders.manage' => ['area' => 'vendite', 'detail' => 'Conferma gli incassi, spedisce, annulla, gestisce i resi e rimborsa; reinvia le fatture.', 'sensitive' => true, 'requires' => ['orders.view']],
        'orders.create' => ['area' => 'vendite', 'detail' => 'Crea ed elimina ordini, note di credito e abbonamenti.', 'sensitive' => true, 'requires' => ['orders.manage']],
        'catalog.view' => ['area' => 'vendite', 'detail' => 'Prodotti, categorie, sconti, bundle e tariffe di spedizione in sola lettura.'],
        'catalog.manage' => ['area' => 'vendite', 'detail' => 'Crea e modifica prodotti, prezzi, sconti, bundle, kit e tariffe; pagina «Pagamenti e spedizioni».', 'sensitive' => true, 'requires' => ['catalog.view']],
        'catalog.create' => ['area' => 'vendite', 'detail' => 'Crea ed elimina prodotti, categorie, sconti, bundle e tariffe.', 'sensitive' => true, 'requires' => ['catalog.manage']],

        'support.view' => ['area' => 'assistenza', 'detail' => 'Ticket e reclami in sola lettura.'],
        'support.manage' => ['area' => 'assistenza', 'detail' => 'Risponde e chiude i ticket, decide i reclami sugli estratti conto.', 'requires' => ['support.view']],
        'support.create' => ['area' => 'assistenza', 'detail' => 'Apre ed elimina ticket.', 'requires' => ['support.manage']],
        'compliance.view' => ['area' => 'assistenza', 'detail' => 'Casi di conformità, sanzioni, pagine personali e materiali promozionali da approvare.'],
        'compliance.manage' => ['area' => 'assistenza', 'detail' => 'Apre casi, applica e revoca sanzioni (sospensione, blocco dei compensi), approva i materiali.', 'sensitive' => true, 'requires' => ['compliance.view']],
        'compliance.create' => ['area' => 'assistenza', 'detail' => 'Apre ed elimina casi di conformità e sanzioni.', 'sensitive' => true, 'requires' => ['compliance.manage']],
        'content.view' => ['area' => 'assistenza', 'detail' => 'Novità, materiali scaricabili, eventi, registro dei download e Lamèss Point in sola lettura.'],
        'content.manage' => ['area' => 'assistenza', 'detail' => 'Pubblica e modifica novità, materiali, eventi e Lamèss Point.', 'requires' => ['content.view']],
        'content.create' => ['area' => 'assistenza', 'detail' => 'Crea ed elimina novità, materiali, eventi e Lamèss Point.', 'requires' => ['content.manage']],
        'lamesspoint.view' => ['area' => 'assistenza', 'detail' => 'Lamèss Point e richieste «Diventa Lamèss Point» in sola lettura.', 'included_in' => ['content.view', 'content.manage']],
        'lamesspoint.manage' => ['area' => 'assistenza', 'detail' => 'Modifica i Lamèss Point sulla mappa e lavora le richieste.', 'requires' => ['lamesspoint.view'], 'included_in' => ['content.manage']],
        'lamesspoint.create' => ['area' => 'assistenza', 'detail' => 'Crea ed elimina i Lamèss Point.', 'requires' => ['lamesspoint.manage'], 'included_in' => ['content.create']],

        'features.manage' => ['area' => 'sistema', 'detail' => 'Accende e spegne le funzionalità e le viste della pagina «Funzionalità e viste».', 'sensitive' => true],

        // Riservato al super_admin: compare nella matrice solo come riga bloccata.
        'users.manage' => ['area' => 'sistema', 'detail' => 'Utenti, ruoli, impostazioni di sistema, log di audit, backup. Mai concedibile.', 'sensitive' => true],
    ];

    /** @return array<string, array{label: string, help: string}> */
    public static function areas(): array
    {
        return self::AREAS;
    }

    /** @return list<string> permessi concedibili di un'area, nell'ordine del catalogo */
    public static function grantableIn(string $area): array
    {
        $grantable = Roles::grantable();

        return array_values(array_filter(
            array_keys(self::PERMISSIONS),
            static fn (string $p): bool => self::PERMISSIONS[$p]['area'] === $area && in_array($p, $grantable, true),
        ));
    }

    public static function areaOf(string $permission): ?string
    {
        return self::PERMISSIONS[$permission]['area'] ?? null;
    }

    public static function isSensitive(string $permission): bool
    {
        return (bool) (self::PERMISSIONS[$permission]['sensitive'] ?? false);
    }

    /** @return list<string> permessi richiesti, in modo diretto */
    public static function requiresOf(string $permission): array
    {
        return self::PERMISSIONS[$permission]['requires'] ?? [];
    }

    /**
     * Permessi più ampi che comprendono già questo. I permessi nati da una funzione che prima stava sotto un altro
     * (per esempio la Tasca sotto `payouts.*`) lo dichiarano qui: chi ha il permesso ampio non perde niente, e quello
     * nuovo si può concedere da solo. Lo applica `Gate::before` in AppServiceProvider.
     *
     * @return list<string>
     */
    public static function grantedThrough(string $permission): array
    {
        return self::PERMISSIONS[$permission]['included_in'] ?? [];
    }

    /**
     * Aggiunge i permessi richiesti (anche a catena) e restituisce l'elenco in ordine di catalogo, senza doppioni.
     * I permessi sconosciuti non si toccano: li rifiuta chi valida.
     *
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public static function close(array $permissions): array
    {
        $set = array_fill_keys($permissions, true);
        $queue = $permissions;
        while ($queue !== []) {
            $current = array_pop($queue);
            foreach (self::requiresOf($current) as $needed) {
                if (! isset($set[$needed])) {
                    $set[$needed] = true;
                    $queue[] = $needed;
                }
            }
        }

        return self::ordered(array_keys($set));
    }

    /**
     * Permessi che non si possono togliere finché ne resta acceso uno che li richiede.
     *
     * @param  list<string>  $permissions
     * @return array<string, list<string>> permesso richiesto => permessi accesi che lo richiedono
     */
    public static function neededBy(array $permissions): array
    {
        $out = [];
        foreach ($permissions as $p) {
            foreach (self::requiresOf($p) as $needed) {
                $out[$needed][] = $p;
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $permissions
     * @return list<string> in ordine di catalogo; i permessi fuori catalogo vanno in coda
     */
    public static function ordered(array $permissions): array
    {
        $order = array_flip(array_keys(self::PERMISSIONS));

        usort($permissions, static fn (string $a, string $b): int => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX) ?: strcmp($a, $b));

        return array_values(array_unique($permissions));
    }

    /**
     * Dall'elenco piatto allo stato del modulo (area => permessi).
     *
     * @param  list<string>  $permissions
     * @return array<string, list<string>>
     */
    public static function splitByArea(array $permissions): array
    {
        $out = array_fill_keys(array_keys(self::AREAS), []);
        foreach (self::ordered($permissions) as $p) {
            $area = self::areaOf($p);
            if ($area !== null) {
                $out[$area][] = $p;
            }
        }

        return $out;
    }

    /**
     * Dallo stato del modulo (area => permessi) all'elenco piatto.
     *
     * @param  array<string, mixed>|null  $state
     * @return list<string>
     */
    public static function flatten(?array $state): array
    {
        $flat = [];
        foreach ($state ?? [] as $values) {
            foreach ((array) $values as $p) {
                $flat[] = (string) $p;
            }
        }

        return self::ordered($flat);
    }

    /**
     * Descrizione per le caselle del modulo: cosa sblocca, cosa richiede, se è sensibile.
     */
    public static function describe(string $permission): string
    {
        $def = self::PERMISSIONS[$permission] ?? null;
        if ($def === null) {
            return '';
        }
        $text = $def['detail'];
        if (! empty($def['sensitive'])) {
            $text = 'Sensibile. '.$text;
        }
        if (! empty($def['requires'])) {
            $text .= ' Include: '.implode(', ', array_map(static fn (string $r): string => $r, $def['requires'])).'.';
        }

        if (! empty($def['included_in'])) {
            $text .= ' Già compreso in: '.implode(', ', array_map(static fn (string $p): string => '«'.Roles::PERMISSIONS[$p].'»', $def['included_in'])).'.';
        }

        return $text;
    }
}
