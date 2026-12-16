<?php

declare(strict_types=1);

namespace App\Domain\Features;

/**
 * Elenco CHIUSO delle funzionalità che l'admin può abilitare o disabilitare (tab, viste, link, pulsanti, sezioni).
 * Si dichiara qui, nel codice: il pannello «Funzionalità e viste» le legge da questo elenco e salva solo le scelte.
 * Una chiave non dichiarata non si può scrivere, e per il codice vale sempre «abilitata».
 *
 * Campi:
 *  - type     module | view | tab | section | link | button | widget
 *  - group    gruppo mostrato nel pannello
 *  - parent   chiave di una funzionalità genitore: se il genitore è spento, lo sono anche i figli
 *  - default  stato quando l'admin non ha deciso nulla
 *  - lock     'system' = non si può spegnere da nessuno (resta visibile nel pannello con il lucchetto)
 *  - super    true = riservata al super_admin (l'admin non la vede se è spenta e non può accenderla)
 *  - bypass   true (default) = il super_admin la vede sempre, anche se spenta per gli altri, così non si chiude fuori
 *  - menu     solo per le voci del menu e i blocchi del cruscotto: gruppo in cui compaiono nella scelta «Voci di menu visibili»
 *  - legacy   true = appartiene al vecchio piano di marketing: sparisce per tutti quando l'admin lo nasconde (LegacyPlan)
 *  - menu_label  etichetta breve della voce nella stessa scelta
 */
final class FeatureRegistry
{
    public const GROUP_CARD = 'Scheda incaricato';

    public const GROUP_BACKOFFICE = 'Back-office (menu e liste)';

    public const GROUP_SITE = 'Sito pubblico';

    public const GROUP_SYSTEM = 'Back-office: pagine di sistema';

    /** @return array<string, array{type: string, label: string, group: string, menu?: string, menu_label?: string, help?: string, parent?: string, default?: bool, lock?: string, super?: bool, bypass?: bool}> */
    public static function all(): array
    {
        $card = self::GROUP_CARD;
        $bo = self::GROUP_BACKOFFICE;

        $defs = [
            // ---- Area dell'incaricato: pagina personale (spenta, sparisce il link «La mia pagina» e le pagine /i/nome non si aprono)
            'area.personal_page' => ['type' => 'module', 'group' => 'Area incaricato e sito', 'label' => 'Pagine personali degli incaricati', 'help' => 'Il link «La mia pagina» nell\'area dell\'incaricato e le pagine pubbliche /i/nome. I contenuti restano.', 'bypass' => false],
            // ---- Area dell'incaricato e del cliente: ogni voce del menu (spenta: sparisce dal menu e l'indirizzo rimanda alla panoramica)
            'area.menu.rete' => ['type' => 'view', 'group' => 'Area incaricato e sito', 'label' => 'Area: «Il mio ramo»', 'help' => 'Il ramo della rete e il dettaglio dei diretti.', 'bypass' => false],
            'area.menu.clienti' => ['type' => 'view', 'group' => 'Area incaricato e sito', 'label' => 'Area: «I miei clienti»', 'bypass' => false],
            'area.menu.referral' => ['type' => 'view', 'group' => 'Area incaricato e sito', 'label' => 'Area: «Referral»', 'help' => 'Link, QR code e inviti.', 'bypass' => false],
            'area.menu.compensi' => ['type' => 'view', 'group' => 'Area incaricato e sito', 'label' => 'Area: «Dettaglio compensi»', 'bypass' => false],
            'area.menu.statini' => ['type' => 'view', 'group' => 'Area incaricato e sito', 'label' => 'Area: «Statini» (e statini bonus)', 'bypass' => false],
            'area.menu.wallet' => ['type' => 'view', 'group' => 'Area incaricato e sito', 'label' => 'Area: «Tasca»', 'help' => 'Resta spenta anche se i prelievi sono disattivati dalle impostazioni.', 'bypass' => false],
            'area.menu.contest' => ['type' => 'view', 'group' => 'Area incaricato e sito', 'label' => 'Area: «Contest»', 'help' => 'Avanzamento nei contest e bonus temporanei. Compare solo se c\'è un contest in corso o un premio maturato.', 'bypass' => false],
            'area.menu.ricevute' => ['type' => 'view', 'group' => 'Area incaricato e sito', 'label' => 'Area: «Ricevute»', 'bypass' => false],
            'area.menu.ordini' => ['type' => 'view', 'group' => 'Area incaricato e sito', 'label' => 'Area: «Ordini»', 'bypass' => false],
            'area.menu.abbonamenti' => ['type' => 'view', 'group' => 'Area incaricato e sito', 'label' => 'Area: «Abbonamenti»', 'bypass' => false],
            'area.menu.novita' => ['type' => 'view', 'group' => 'Area incaricato e sito', 'label' => 'Area: «Novità»', 'bypass' => false],
            'area.menu.materiali' => ['type' => 'view', 'group' => 'Area incaricato e sito', 'label' => 'Area: «Materiali»', 'bypass' => false],
            'area.menu.eventi' => ['type' => 'view', 'group' => 'Area incaricato e sito', 'label' => 'Area: «Eventi»', 'bypass' => false],
            'area.menu.conformita' => ['type' => 'view', 'group' => 'Area incaricato e sito', 'label' => 'Area: «Conformità»', 'bypass' => false],
            'area.menu.onboarding' => ['type' => 'view', 'group' => 'Area incaricato e sito', 'label' => 'Area: «Documenti»', 'help' => 'Contratto, documenti e IBAN dell\'incaricato.', 'bypass' => false],
            'area.menu.assistenza' => ['type' => 'view', 'group' => 'Area incaricato e sito', 'label' => 'Area: «Assistenza»', 'bypass' => false],
            'area.menu.profilo' => ['type' => 'view', 'group' => 'Area incaricato e sito', 'label' => 'Area: «I miei dati»', 'help' => 'Dati personali, indirizzi e password: non si può spegnere.', 'lock' => 'system'],
            // ---- Sito pubblico
            'site.shop' => ['type' => 'module', 'group' => 'Area incaricato e sito', 'label' => 'Negozio e carrello', 'help' => 'Spento: /negozio e il carrello rimandano alla home e spariscono prezzi e pulsanti di acquisto. Ordini e dati restano.', 'bypass' => false],
            'site.piano_compensi' => ['type' => 'view', 'group' => 'Area incaricato e sito', 'label' => 'Pagina «Il piano compensi»', 'help' => 'La pagina pubblica /piano-compensi e il suo link nel menu dell\'area.', 'bypass' => false],
            'area.menu.cessione' => ['type' => 'view', 'group' => 'Area incaricato e sito', 'label' => 'Area: «Cessione del codice»', 'help' => 'Il modulo per cedere il codice attività, che si apre da «I miei dati».', 'bypass' => false],
            'area.menu.diventa' => ['type' => 'view', 'group' => 'Area incaricato e sito', 'label' => 'Area: «Diventa Incaricato»', 'help' => 'Il modulo con cui un cliente chiede di diventare Incaricato e il riquadro che lo invita a farlo. Spento, nessun cliente può più inviare la richiesta dall\'area.', 'bypass' => false],

            // ---- Sito pubblico: le pagine della vetrina (spente: spariscono dal menu e dal piè di pagina, l'indirizzo rimanda alla home)
            'site.front.prodotto' => ['type' => 'view', 'group' => self::GROUP_SITE, 'label' => 'Pagina «Il prodotto»', 'help' => '/il-prodotto', 'bypass' => false],
            'site.front.perche' => ['type' => 'view', 'group' => self::GROUP_SITE, 'label' => 'Pagina «Perché Lamèss»', 'help' => '/perche-lamess', 'bypass' => false],
            'site.front.scienza' => ['type' => 'view', 'group' => self::GROUP_SITE, 'label' => 'Pagina «La scienza»', 'help' => '/la-scienza', 'bypass' => false],
            'site.front.lavora' => ['type' => 'view', 'group' => self::GROUP_SITE, 'label' => 'Pagina «Lavora con noi»', 'help' => '/lavora-con-noi', 'bypass' => false],
            'site.front.chi_siamo' => ['type' => 'view', 'group' => self::GROUP_SITE, 'label' => 'Pagina «Chi siamo»', 'help' => '/chi-siamo', 'bypass' => false],
            'site.front.faq' => ['type' => 'view', 'group' => self::GROUP_SITE, 'label' => 'Pagina «Domande frequenti»', 'help' => '/domande', 'bypass' => false],
            'site.front.contatti' => ['type' => 'view', 'group' => self::GROUP_SITE, 'label' => 'Pagina «Contatti»', 'help' => '/contatti', 'bypass' => false],
            'site.front.point' => ['type' => 'view', 'group' => self::GROUP_SITE, 'label' => 'Pagina «Lamèss Point» (mappa)', 'help' => '/lamess-point e la voce nel menu e nel piè di pagina. Spenta: l\'indirizzo rimanda alla home. I punti restano nel back-office.', 'bypass' => false, 'default' => false],
            'site.front.point_request' => ['type' => 'module', 'group' => self::GROUP_SITE, 'label' => 'Lamèss Point: modulo «Diventa Lamèss Point»', 'help' => 'Il modulo in fondo alla pagina /lamess-point. Vale solo con la pagina «Lamèss Point» accesa. Le richieste arrivano in Vendite → Richieste Lamèss Point.', 'bypass' => false],
            'site.apply' => ['type' => 'module', 'group' => self::GROUP_SITE, 'label' => 'Candidature (modulo «Candidati»)', 'help' => 'Il modulo /candidati e il pulsante «Candidati» del sito. Le candidature già ricevute restano in Rete → Candidature.', 'bypass' => false],
            'site.badge_verify' => ['type' => 'view', 'group' => self::GROUP_SITE, 'label' => 'Verifica pubblica del tesserino', 'help' => 'La pagina che si apre dal QR code del tesserino. Spenta, il QR code non verifica più nulla.', 'bypass' => false],
            // ---- Sito pubblico: pagine legali (le prime due sono richieste dalla legge e dal pagamento: protette)
            'site.legal.privacy' => ['type' => 'view', 'group' => self::GROUP_SITE, 'label' => 'Pagina «Privacy»', 'help' => 'Protetta: è richiesta per legge e dalla conferma dell\'ordine.', 'lock' => 'system'],
            'site.legal.termini' => ['type' => 'view', 'group' => self::GROUP_SITE, 'label' => 'Pagina «Termini e condizioni»', 'help' => 'Protetta: è richiesta dalla conferma dell\'ordine.', 'lock' => 'system'],
            'site.legal.politiche_reso' => ['type' => 'view', 'group' => self::GROUP_SITE, 'label' => 'Pagina «Politiche di reso»', 'help' => '/politiche-di-reso', 'bypass' => false],
            'site.legal.regolamento' => ['type' => 'view', 'group' => self::GROUP_SITE, 'label' => 'Pagina «Regolamento»', 'help' => '/regolamento. È allegato alla lettera di incarico: spento, il link nella lettera rimanda alla home.', 'bypass' => false],
            'site.legal.lettera_incarico' => ['type' => 'view', 'group' => self::GROUP_SITE, 'label' => 'Pagina «Lettera di incarico» (testo pubblico)', 'help' => '/lettera-di-incarico. Non tocca la firma della lettera nell\'area dell\'Incaricato.', 'bypass' => false],
            'site.legal.liberatoria_foto' => ['type' => 'view', 'group' => self::GROUP_SITE, 'label' => 'Pagina «Liberatoria foto»', 'help' => '/liberatoria-foto', 'bypass' => false],
            // ---- Scheda incaricato: tab
            'consultant360.tab.overview' => ['type' => 'tab', 'group' => $card, 'label' => 'Tab «Riepilogo e carriera»', 'help' => 'Avanzamento di carriera, cosa manca per il livello successivo, attività del mese.'],
            'consultant360.tab.profile' => ['type' => 'tab', 'group' => $card, 'label' => 'Tab «Anagrafica e contratto»', 'help' => 'Dati personali, sponsor, contratto IVD, canone annuale, onboarding.'],
            'consultant360.tab.network' => ['type' => 'tab', 'group' => $card, 'label' => 'Tab «Rete»', 'help' => 'Sponsor, storico sponsor, diretti, clienti assegnati.'],
            'consultant360.tab.volumes' => ['legacy' => true, 'type' => 'tab', 'group' => $card, 'label' => 'Tab «Volumi e rank»', 'help' => 'PVF, PVC e PR mese per mese; qualifiche raggiunte e premi.'],
            'consultant360.tab.commissions' => ['type' => 'tab', 'group' => $card, 'label' => 'Tab «Commissioni»', 'help' => 'Righe di commissione per periodo, con la spiegazione.'],
            'consultant360.tab.wallet' => ['type' => 'tab', 'group' => $card, 'label' => 'Tab «Liquidazioni e pagamenti»', 'help' => 'Liquidazioni mensili, pagamenti, IBAN mascherato.'],
            'consultant360.tab.sales' => ['type' => 'tab', 'group' => $card, 'label' => 'Tab «Ordini e movimenti PV»', 'help' => 'Ordini a nome dell’incaricato e ultimi movimenti PV.'],
            'consultant360.tab.documents' => ['type' => 'tab', 'group' => $card, 'label' => 'Tab «Documenti e KYC»', 'help' => 'Documenti caricati, stato di verifica, chi ha verificato.'],
            'consultant360.tab.audit' => ['type' => 'tab', 'group' => $card, 'label' => 'Tab «Audit»', 'help' => 'Registro delle operazioni sull’incaricato. Solo super_admin.', 'lock' => 'system', 'super' => true],
            // ---- Scheda incaricato: parti fisse
            'consultant360.section.timeline' => ['type' => 'section', 'group' => $card, 'label' => 'Colonna «Storico»', 'help' => 'Tutti gli eventi dell’incaricato in ordine di data, con le note interne.'],
            'consultant360.section.notes' => ['type' => 'section', 'group' => $card, 'label' => 'Note interne', 'help' => 'Pulsante «Aggiungi nota» e note fissate in alto.', 'parent' => 'consultant360.section.timeline'],
            'consultant360.section.counters' => ['type' => 'section', 'group' => $card, 'label' => 'Pulsanti-contatore', 'help' => 'La riga di pulsanti con i numeri (ordini, movimenti, liquidazioni…) che aprono le liste filtrate.'],
            // ---- Scheda incaricato: contatori
            'consultant360.counter.directs' => ['type' => 'link', 'group' => $card, 'label' => 'Contatore «1° liv.»', 'parent' => 'consultant360.section.counters'],
            'consultant360.counter.customers' => ['type' => 'link', 'group' => $card, 'label' => 'Contatore «Clienti»', 'parent' => 'consultant360.section.counters'],
            'consultant360.counter.orders' => ['type' => 'link', 'group' => $card, 'label' => 'Contatore «Ordini»', 'parent' => 'consultant360.section.counters'],
            'consultant360.counter.movements' => ['legacy' => true, 'type' => 'link', 'group' => $card, 'label' => 'Contatore «Movimenti PV»', 'parent' => 'consultant360.section.counters'],
            'consultant360.counter.settlements' => ['type' => 'link', 'group' => $card, 'label' => 'Contatore «Liquidazioni»', 'parent' => 'consultant360.section.counters'],
            'consultant360.counter.payouts' => ['type' => 'link', 'group' => $card, 'label' => 'Contatore «Pagamenti»', 'parent' => 'consultant360.section.counters'],
            'consultant360.counter.contracts' => ['type' => 'link', 'group' => $card, 'label' => 'Contatore «Contratti IVD»', 'parent' => 'consultant360.section.counters'],
            'consultant360.counter.kyc' => ['type' => 'link', 'group' => $card, 'label' => 'Contatore «Documenti KYC»', 'parent' => 'consultant360.section.counters'],
            'consultant360.counter.fees' => ['type' => 'link', 'group' => $card, 'label' => 'Contatore «Canoni»', 'parent' => 'consultant360.section.counters'],
            // ---- Scheda incaricato: azioni
            'consultant360.action.move_sponsor' => ['type' => 'button', 'group' => $card, 'label' => 'Pulsante «Sposta / cambia sponsor»', 'help' => 'Eccezione al Reg. 2.10.a: solo in casi estremi (motivo obbligatorio, finisce nel log). Lo vedono il super_admin e gli admin con il permesso «ristrutturare la rete».'],
            'consultant360.action.reassign_clients' => ['type' => 'button', 'group' => $card, 'label' => 'Pulsante «Riassegna i clienti»'],
            'consultant360.action.force_rank' => ['type' => 'button', 'group' => $card, 'label' => 'Pulsante «Forza qualifica»'],
            'consultant360.action.hold_rank' => ['type' => 'button', 'group' => $card, 'label' => 'Pulsante «Mantieni qualifica»', 'help' => 'Piano Incaricati: mantiene la qualifica attuale di un incaricato fino a una data scelta, senza ricalcolo al ribasso.'],
            'consultant360.action.suspend' => ['type' => 'button', 'group' => $card, 'label' => 'Pulsanti «Sospendi» e «Riattiva»'],
            'consultant360.action.make_customer' => ['type' => 'button', 'group' => $card, 'label' => 'Pulsante «Fai diventare cliente»', 'help' => 'Nella lista incaricati e nella scheda: l\'incaricato torna solo cliente (declassato se senza storico, altrimenti cessato). Solo il super_admin: l\'admin non lo vede mai.', 'super' => true],
            'consultant360.action.terminate' => ['type' => 'button', 'group' => $card, 'label' => 'Pulsante «Cessa»'],
            'consultant360.action.reveal_iban' => ['type' => 'button', 'group' => $card, 'label' => 'Mostra l\'IBAN per intero', 'help' => 'Spento: l\'IBAN resta sempre mascherato. Acceso: chi ha il permesso può mostrarlo, e ogni visualizzazione finisce nel log.', 'default' => false],
        ];

        // ---- Back-office: ogni voce del menu si può spegnere (si nasconde il link e si blocca anche l'indirizzo diretto).
        // slug => [etichetta, gruppo del menu]. Lo slug è quello della risorsa Filament, con «_» al posto di «-».
        $lists = [
            'consultants' => ['Incaricati', 'Rete'], 'customers' => ['Clienti', 'Rete'], 'ivd_contracts' => ['Contratti IVD', 'Rete'],
            'kyc_documents' => ['Documenti KYC', 'Rete'], 'annual_fees' => ['Canoni annuali', 'Rete'], 'account_transfers' => ['Cessioni del codice', 'Rete'],
            'inheritance_cases' => ['Successioni', 'Rete'], 'referral_invites' => ['Inviti referral', 'Rete'], 'membership_applications' => ['Candidature', 'Rete'],
            'periods' => ['Periodi', 'Compensi'], 'pv_movements' => ['Movimenti PV', 'Compensi'], 'point_grants' => ['Punti assegnati', 'Compensi'], 'comp_plan_versions' => ['Piano compensi', 'Compensi'],
            'settlements' => ['Liquidazioni', 'Compensi'], 'payouts' => ['Pagamenti', 'Compensi'], 'commission_receipts' => ['Ricevute provvigionali', 'Compensi'],
            'bonus_struttura' => ['Bonus di Struttura', 'Compensi'], 'contest' => ['Contest e bonus temporanei', 'Compensi'], 'premi_contest' => ['Premi dei contest', 'Compensi'], 'wallet_transactions' => ['Movimenti wallet', 'Compensi'], 'withdrawal_requests' => ['Prelievi su richiesta', 'Compensi'], 'rank_helps' => ['Agenti regalati', 'Compensi'],
            'orders' => ['Ordini', 'Vendite'], 'invoices' => ['Fatture', 'Vendite'], 'credit_notes' => ['Note di credito', 'Vendite'],
            'products' => ['Prodotti', 'Vendite'], 'product_categories' => ['Categorie', 'Vendite'], 'discounts' => ['Sconti', 'Vendite'],
            'bundle_rules' => ['Bundle e omaggi', 'Vendite'], 'shipping_rates' => ['Tariffe di spedizione', 'Vendite'], 'subscriptions' => ['Abbonamenti', 'Vendite'],
            'lamess_points' => ['Lamèss Point', 'Vendite'], 'lamess_point_requests' => ['Richieste Lamèss Point', 'Vendite'],
            'tickets' => ['Ticket e reclami', 'Assistenza'], 'compliance_cases' => ['Casi di conformità', 'Assistenza'], 'sanctions' => ['Sanzioni', 'Assistenza'],
            'promo_materials' => ['Materiali da approvare', 'Assistenza'], 'consultant_pages' => ['Pagine personali', 'Assistenza'], 'corporate_events' => ['Eventi e corsi', 'Assistenza'], 'downloads' => ['Materiali scaricabili', 'Assistenza'],
            'download_logs' => ['Registro download', 'Assistenza'], 'news_posts' => ['Novità', 'Assistenza'],
            'import_reconciliations' => ['Riconciliazioni import', 'Sistema'],
        ];
        foreach ($lists as $slug => [$label, $menu]) {
            $defs["backoffice.resource.{$slug}"] = ['type' => 'view', 'group' => $bo, 'menu' => $menu, 'label' => "Elenco «{$label}»", 'menu_label' => $label, 'help' => $slug === 'consultants' ? 'Spegnerlo nasconde anche la scheda incaricato.' : null];
        }
        $defs['backoffice.resource.consultants']['bypass'] = true;
        $defs['backoffice.resource.pv_movements']['legacy'] = true;

        // ---- Back-office: pagine del menu che non sono elenchi
        $pages = [
            'albero_rete' => ['Albero della rete', 'Rete'], 'lettera_incarico' => ['Lettera di incarico', 'Rete'], 'regolamento_incaricati' => ['Regolamento incaricati', 'Rete'], 'elenco_livelli' => ['Elenco per livelli', 'Rete'],
            'confronto_qualifiche' => ['Confronto qualifiche', 'Compensi'],
            'compensi_mese' => ['Compensi del mese', 'Compensi'],
            'bonifici_in_sospeso' => ['Bonifici in sospeso', 'Compensi'],
            'simulazione_incaricati' => ['Simulazione incaricati', 'Compensi'],
            'cruscotto_vendite' => ['Cruscotto vendite', 'Vendite'], 'negozio_pagamenti' => ['Pagamenti e spedizioni', 'Vendite'],
            'statistiche_sito' => ['Statistiche sito', 'Sistema'],
        ];
        foreach ($pages as $slug => [$label, $menu]) {
            $defs["backoffice.page.{$slug}"] = ['type' => 'view', 'group' => $bo, 'menu' => $menu, 'label' => "Pagina «{$label}»", 'menu_label' => $label];
        }

        $defs['backoffice.page.confronto_qualifiche']['legacy'] = true;

        // ---- Back-office: pagine e liste di sistema, riservate al super_admin. L'admin non le vede né le può accendere;
        // spegnerle le nasconde anche al super_admin (che le riaccende da qui: «Funzionalità e viste» non si spegne mai).
        $system = [
            ['backoffice.resource.users', 'Elenco «Utenti»', 'Gli utenti del portale e i loro accessi.'],
            ['backoffice.resource.audit_logs', 'Elenco «Log di audit»', 'Il registro delle operazioni.'],
            ['backoffice.resource.languages', 'Elenco «Lingue»', 'Le lingue del sito.'],
            ['backoffice.resource.translation_strings', 'Elenco «Traduzioni»', 'Le frasi tradotte del sito.'],
            ['backoffice.page.impostazioni', 'Pagina «Impostazioni di sistema»', 'Spenta, i parametri di sistema non si aprono più finché non la riaccendi da qui.'],
            ['backoffice.page.ruoli_permessi', 'Pagina «Ruoli e permessi»', null],
            ['backoffice.page.backup', 'Pagina «Backup»', null],
            ['backoffice.page.verifica_audit', 'Pagina «Verifica del log»', null],
            ['backoffice.page.controllo_messa_online', 'Pagina «Controllo messa online»', null],
        ];
        foreach ($system as [$key, $label, $help]) {
            $defs[$key] = ['type' => 'view', 'group' => self::GROUP_SYSTEM, 'label' => $label, 'super' => true, 'bypass' => false] + ($help !== null ? ['help' => $help] : []);
        }
        $defs['backoffice.page.piano_precedente'] = ['type' => 'view', 'group' => self::GROUP_SYSTEM, 'label' => 'Pagina «Visibilità piano precedente»', 'help' => 'Il pulsante che nasconde o mostra il vecchio piano di marketing. Il super_admin la vede sempre.', 'super' => true];
        $defs['backoffice.page.funzionalita'] = ['type' => 'view', 'group' => self::GROUP_SYSTEM, 'label' => 'Pagina «Funzionalità e viste»', 'help' => 'Questa pagina: non si può spegnere.', 'lock' => 'system'];

        // ---- Back-office: blocchi della pagina iniziale (Cruscotto)
        $widgets = [
            'kpi' => 'Indicatori del periodo', 'rank_distribution' => 'Incaricati per qualifica',
            'commissions_by_type' => 'Compensi per tipo di bonus', 'scheduler' => 'Operazioni automatiche',
        ];
        foreach ($widgets as $slug => $label) {
            $defs["backoffice.widget.{$slug}"] = ['type' => 'widget', 'group' => $bo, 'menu' => 'Cruscotto', 'label' => "Cruscotto: «{$label}»", 'menu_label' => $label];
        }
        $defs['backoffice.consultants_list.tabs'] = ['type' => 'section', 'group' => $bo, 'label' => 'Elenco incaricati: schede per stato', 'help' => 'Le schede «Attivi», «Sospesi», «Da completare»… con i conteggi sopra la tabella.', 'parent' => 'backoffice.resource.consultants'];
        $defs['backoffice.consultants_list.volumes'] = ['legacy' => true, 'type' => 'section', 'group' => $bo, 'label' => 'Elenco incaricati: colonne PR', 'help' => 'PR personali e di gruppo dell\'ultimo calcolo.', 'parent' => 'backoffice.resource.consultants'];
        $defs['backoffice.consultants_list.balance'] = ['type' => 'section', 'group' => $bo, 'label' => 'Elenco incaricati: «Da pagare» e filtro saldo', 'help' => 'Saldo delle liquidazioni aperte non ancora in un pagamento.', 'parent' => 'backoffice.resource.consultants'];

        // valori di default e pulizia
        foreach ($defs as $key => &$d) {
            $d['default'] ??= true;
            $d['super'] ??= false;
            $d['bypass'] ??= true;
            if (($d['help'] ?? null) === null) {
                unset($d['help']);
            }
        }
        unset($d);

        return $defs;
    }

    /** Gruppi nell'ordine in cui compaiono nella scelta delle voci di menu. */
    public const MENU_GROUPS = ['Cruscotto', 'Rete', 'Compensi', 'Vendite', 'Assistenza', 'Sistema'];

    /**
     * Le voci di menu (e i blocchi del cruscotto) che il super_admin può mostrare o nascondere a un utente.
     *
     * @return array<string, array<string, string>> gruppo => [chiave => etichetta]
     */
    public static function menuEntries(): array
    {
        $out = [];
        foreach (self::all() as $key => $d) {
            if (isset($d['menu'])) {
                $out[$d['menu']][$key] = $d['menu_label'] ?? $d['label'];
            }
        }
        uksort($out, static fn (string $a, string $b): int => array_search($a, self::MENU_GROUPS, true) <=> array_search($b, self::MENU_GROUPS, true));

        return $out;
    }

    /** @return list<string> chiavi di tutte le voci di menu e blocchi del cruscotto */
    public static function menuKeys(): array
    {
        return array_values(array_merge(...array_map('array_keys', array_values(self::menuEntries()))));
    }

    public static function has(string $key): bool
    {
        return isset(self::all()[$key]);
    }

    /** @return array<string, array<string, mixed>>|null */
    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    /** @return list<string> chiavi dei discendenti diretti e indiretti */
    public static function descendants(string $key): array
    {
        $out = [];
        foreach (self::all() as $k => $d) {
            if (($d['parent'] ?? null) === $key) {
                $out[] = $k;
                array_push($out, ...self::descendants($k));
            }
        }

        return $out;
    }

    /** Nome del tipo in italiano per il pannello. */
    public static function typeLabel(string $type): string
    {
        return ['module' => 'Area', 'view' => 'Vista', 'tab' => 'Tab', 'section' => 'Sezione', 'link' => 'Link', 'button' => 'Pulsante', 'widget' => 'Grafico'][$type] ?? $type;
    }
}
