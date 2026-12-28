<?php

/** Parametri della rete e dell'anagrafica (modificabili da .env). I parametri del piano compensi sono in config/lamess/*.json. */
return [
    // Reg. 2.10.b: attesa prima di poter tornare incaricato dopo una cessazione
    'reenrollment_days' => (int) env('LAMESS_REENROLLMENT_DAYS', 180),
    // Stati da cui è possibile sponsorizzare nuovi incaricati
    'sponsoring_statuses' => ['active'],

    // Referral (RF-002)
    'referral_cookie_name' => 'lm_ref',
    'referral_cookie_days' => (int) env('LAMESS_REFERRAL_COOKIE_DAYS', 15),
    'referral_invite_cookie_name' => 'lm_inv',
    // pagine personali pubbliche degli incaricati (/i/{slug}); con «approval» ogni modifica passa dal Consorzio prima di andare online
    // «staff_only»: fase di prova, le pagine le vede e le modifica solo chi ha accesso al back-office (nessuna pagina è pubblica)
    'personal_pages' => ['enabled' => (bool) env('LAMESS_PERSONAL_PAGES', true), 'approval' => (bool) env('LAMESS_PERSONAL_PAGES_APPROVAL', true), 'staff_only' => (bool) env('LAMESS_PERSONAL_PAGES_STAFF_ONLY', false),
        // Attivazione su richiesta: l'incaricato la chiede e paga (prodotto «Pagina Incaricato Lamèss» su kmoney.it, incassa il conto di KNM); il Consorzio conferma o la regala. Vale `validity_months` mesi.
        'activation_required' => (bool) env('LAMESS_PERSONAL_PAGES_ACTIVATION', true), 'price' => env('LAMESS_PERSONAL_PAGES_PRICE', '150.00'),
        'pay_url' => env('LAMESS_PERSONAL_PAGES_PAY_URL', 'https://kmoney.it/shop/169'), 'register_url' => env('LAMESS_PERSONAL_PAGES_REGISTER_URL', 'https://kmoney.it/register'), 'recharge_url' => env('LAMESS_PERSONAL_PAGES_RECHARGE_URL', 'https://kmoney.it/ricarica'),
        'validity_months' => (int) env('LAMESS_PERSONAL_PAGES_MONTHS', 12), 'reminder_days' => (int) env('LAMESS_PERSONAL_PAGES_REMINDER_DAYS', 30),
        // Pagamento automatico: «Paga con KMoney» crea una richiesta di pagamento sul conto di KNM (non di Kadeo Group) e KMoney avvisa il portale. Spento finché non sono inseriti token e segreto.
        // Il token e il segreto stanno solo nel .env; il conto di KNM è un'impostazione (Impostazioni → Rete), non una costante del codice.
        'kmoney' => ['enabled' => (bool) env('LAMESS_PERSONAL_PAGES_KMONEY', false), 'account' => env('LAMESS_PERSONAL_PAGES_KMONEY_ACCOUNT', ''),
            'api_token' => env('KMONEY_KNM_API_TOKEN'), 'webhook_secret' => env('KMONEY_KNM_WEBHOOK_SECRET')]],
    // massimo di inviti che un incaricato può creare in 24 ore (0 = nessun limite)
    'referral_invites_per_day' => (int) env('LAMESS_REFERRAL_INVITES_PER_DAY', 50),
    // Registrazione solo su invito: ci si iscrive soltanto da un link referral (/r/CODICE), da un invito personale o con un cookie referral valido.
    // Spento: la registrazione è aperta a tutti. Modificabile da Impostazioni di sistema → Sito.
    'registration_invite_only' => (bool) env('LAMESS_REGISTRATION_INVITE_ONLY', true),
    // Negozio: i non collegati vedono le pagine dei prodotti (restano indicizzabili) ma senza prezzi, e non possono usare il carrello.
    // Spento: prezzi e carrello visibili a tutti, come prima. Modificabile da Impostazioni di sistema → Sito.
    'shop_login_required' => (bool) env('LAMESS_SHOP_LOGIN_REQUIRED', true),
    // OPEN-20: incaricato "casa" per i FAN senza referral (codice attività); null = nessuno
    'default_consultant_code' => env('LAMESS_DEFAULT_CONSULTANT_CODE'),
    // Il cliente può inviare la richiesta di diventare incaricato solo dopo aver pagato il primo ordine (la prima box).
    // Spento di default: il PMK dice che diventare Incaricato non richiede acquisti. Modificabile da Impostazioni di sistema.
    'require_first_box_to_apply' => (bool) env('LAMESS_REQUIRE_FIRST_BOX', false),

    // Statistiche del sito (pagina «Statistiche sito»): senza servizi esterni, IP troncato; i dati più vecchi si cancellano da soli
    'analytics' => [
        'enabled' => (bool) env('LAMESS_ANALYTICS', true),
        'retention_days' => (int) env('LAMESS_ANALYTICS_RETENTION_DAYS', 180),
        'online_minutes' => 5,
    ],

    // Dati societari mostrati nel footer (ripresi da lamess.it); modificabili da .env
    'company' => [
        'name' => env('LAMESS_COMPANY_NAME', 'CONSORZIO KADEO GROUP'),
        'brand_owner' => env('LAMESS_COMPANY_BRAND', 'KADEO GROUP'),
        'address' => env('LAMESS_COMPANY_ADDRESS', 'VIA G FERRARIS 63 - AREZZO'),
        'vat' => env('LAMESS_COMPANY_VAT', '02530190517'),
        'pec' => env('LAMESS_COMPANY_PEC', 'kadeogroup@pec.it'),
        'email' => env('LAMESS_COMPANY_EMAIL', 'info@lamess.it'),
    ],

    // Rubrica indirizzi di spedizione per utente (la fatturazione è un solo indirizzo, nel profilo)
    'max_shipping_addresses' => 10,

    // Codice attività incaricato: prefisso + numero progressivo
    'consultant_code_prefix' => env('LAMESS_CODE_PREFIX', 'LM'),
    'consultant_code_width' => 5,

    // Lettera di Incarico IVD
    'ivd_template_version' => env('LAMESS_IVD_TEMPLATE', '2026-2'),
    'ivd_term_months' => 12,
    'adult_age' => 18,

    // Firma elettronica: 'fake' (solo sviluppo, mostra l'OTP a schermo) | 'email' (OTP inviato per email all'indirizzo dell'account, richiede l'invio email attivo) | futuri provider esterni dietro SignatureProvider
    'signature_driver' => env('LAMESS_SIGNATURE_DRIVER', 'fake'),

    // KYC / onboarding (RF-014)
    'kyc_driver' => env('LAMESS_KYC_DRIVER', 'manual'),          // manual | stripe_identity
    'kyc_required_documents' => ['photo', 'id_document'],
    // Richiesta documenti dall'admin: giorni per rispondere (0 = nessuna scadenza) e promemoria (giorni dalla richiesta)
    'kyc_request_due_days' => (int) env('LAMESS_KYC_REQUEST_DUE_DAYS', 7),
    'kyc_request_reminder_days' => [3, 6],
    // Documento rifiutato e non ricaricato: promemoria (giorni dal rifiuto)
    'kyc_rejected_reminder_days' => [3, 7],
    // Motivi predefiniti di rifiuto: etichetta (visibile all'incaricato) e consiglio per ricaricare
    'kyc_reject_reasons' => [
        'unreadable' => ['label' => 'Immagine non leggibile o sfocata', 'hint' => 'Fotografa il documento con buona luce, a fuoco e senza riflessi.'],
        'expired' => ['label' => 'Documento scaduto', 'hint' => 'Carica un documento in corso di validità.'],
        'mismatch' => ['label' => 'Dati non corrispondenti al tuo profilo', 'hint' => 'Controlla che nome, cognome e dati del documento coincidano con quelli del profilo, oppure aggiorna il profilo.'],
        'incomplete' => ['label' => 'Documento incompleto', 'hint' => 'Carica il documento intero, fronte e retro, senza parti tagliate.'],
        'wrong_type' => ['label' => 'Tipo di documento non corretto', 'hint' => 'Carica il documento indicato nella richiesta.'],
        'photo_not_compliant' => ['label' => 'Foto non conforme', 'hint' => 'Foto formato tessera, volto ben visibile, sfondo neutro e abbigliamento professionale.'],
        'other' => ['label' => 'Altro motivo', 'hint' => ''],
    ],
    'kyc_document_types' => [
        'photo' => 'Foto formato tessera (abbigliamento professionale)',
        'id_document' => "Documento d'identità",
        'tax_code_document' => 'Codice fiscale / tessera sanitaria',
        'iban_proof' => 'Prova di intestazione IBAN',
    ],

    // Pagina pubblica «Come funziona» (/come-funziona): mostra anche gli importi in euro negli esempi? Spento: solo percentuali e qualifiche
    'how_it_works_show_euro' => (bool) env('LAMESS_HOW_IT_WORKS_SHOW_EURO', false),

    // Canone annuale (RF-020…023)
    'annual_fee_enabled' => (bool) env('LAMESS_ANNUAL_FEE_ENABLED', true),   // spento: nessun canone, i rinnovi sono gratuiti
    'annual_fee_amount' => env('LAMESS_ANNUAL_FEE', '19.00'),               // IVA compresa
    'annual_fee_first_paid_year' => 2,           // il primo anno è gratuito
    'annual_fee_grace_days' => (int) env('LAMESS_FEE_GRACE_DAYS', 0), // OPEN-24
    'annual_fee_reminder_days' => [30, 7, 1],

    // Invio email: SPENTO finché il lavoro non è concluso. Con false ogni messaggio (notifiche, reset password, ecc.)
    // viene annullato prima della consegna e scritto solo nel log (storage/logs/laravel.log).
    'mail_enabled' => (bool) env('LAMESS_MAIL_ENABLED', false),

    // Chiave per la catena di hash del log di audit (vuoto = derivata da APP_KEY). Cambiarla rende illeggibile il log precedente.
    'audit_key' => env('LAMESS_AUDIT_KEY'),
    // Chiave con cui sono firmate le prime righe del log (fino all'id indicato) quando il log è stato importato da un altro ambiente: la catena resta una sola e le righe non si toccano.
    'audit_key_previous' => env('LAMESS_AUDIT_KEY_PREVIOUS'),
    'audit_key_previous_until' => (int) env('LAMESS_AUDIT_KEY_PREVIOUS_UNTIL', 0),

    // Installazione guidata (cPanel, senza terminale): la pagina /installazione esiste SOLO se qui c'è un token di almeno 24 caratteri,
    // finché non esiste un super_admin e non c'è il file storage/app/installed.lock. Dopo l'uso si toglie il token dal .env.
    'install_token' => env('LAMESS_INSTALL_TOKEN'),

    // Sicurezza back-office: 2FA (app di autenticazione) obbligatorio per tutti gli utenti del pannello.
    'admin_2fa_required' => (bool) env('ADMIN_2FA_REQUIRED', true),

    // Negozio e fatturazione (F2)
    'eur_per_pv' => env('LAMESS_EUR_PER_PV', '1.23'),            // PV suggerito = imponibile / 1,23 (RF-040)
    'default_vat_rate' => '22.00',
    // Cosa vede un incaricato delle persone sotto di lui (decide l'admin da Impostazioni di sistema). I dati fiscali non si mostrano mai.
    'network' => [
        'downline_contacts' => true,  // email e telefono degli incaricati del proprio ramo
        'downline_place' => true,     // città e provincia degli incaricati del proprio ramo
    ],
    'shop_countries' => array_values(array_filter(array_map('trim', explode(',', strtoupper((string) env('LAMESS_SHOP_COUNTRIES', 'IT')))))), // mercati aperti (RF-036): es. LAMESS_SHOP_COUNTRIES=IT,DE,FR nel .env
    // Paesi UE (per scegliere la Natura delle righe a IVA 0 nella fattura elettronica)
    'eu_countries' => ['AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE'],
    // Natura per le righe a IVA 0 verso clienti italiani (N2.2 non soggette; N4 esenti): da confermare con il commercialista
    'vat_zero_nature' => env('LAMESS_VAT_ZERO_NATURE', 'N2.2'),
    'country_names' => ['IT' => 'Italia', 'DE' => 'Germania', 'FR' => 'Francia', 'ES' => 'Spagna', 'AT' => 'Austria', 'CH' => 'Svizzera', 'BE' => 'Belgio', 'NL' => 'Paesi Bassi', 'PT' => 'Portogallo', 'GB' => 'Regno Unito', 'IE' => 'Irlanda', 'LU' => 'Lussemburgo', 'SM' => 'San Marino', 'MT' => 'Malta', 'GR' => 'Grecia', 'US' => 'Stati Uniti'],
    'payment_driver' => env('LAMESS_PAYMENT_DRIVER', env('APP_ENV') === 'production' ? 'stripe' : 'fake'),   // fake (solo sviluppo) | stripe: ogni pagamento con carta passa da Stripe
    'kmoney_driver' => env('LAMESS_KMONEY_DRIVER', 'fake'),   // fake | api | off
    // Connessione a KMoney (kmoney-app): OAuth2 + mandato di pagamento. Le credenziali arrivano da KMoney (client «kshop»).
    'kmoney' => [
        'base_url' => rtrim((string) env('KMONEY_BASE_URL', ''), '/'),
        'client_id' => env('KMONEY_CLIENT_ID'),
        'client_secret' => env('KMONEY_CLIENT_SECRET'),
        'api_token' => env('KMONEY_API_TOKEN'),             // token API del conto venditore (abilità write): serve ai rimborsi
        'seller_account' => env('KMONEY_SELLER_ACCOUNT'),   // numero di conto KY (KYB…) di Lamèss che incassa
        'webhook_secret' => env('KMONEY_WEBHOOK_SECRET'),
        'mandate_limit_ky' => env('KMONEY_MANDATE_LIMIT_KY', 1500),   // tetto per singolo acquisto proposto nella pagina del mandato (KY); 0 = non proporre
        'register_url' => env('KMONEY_REGISTER_URL'),       // pagina di registrazione di KMoney; vuoto = «{base_url}/register»
    ],
    // Vantaggio KMoney mostrato nel checkout: ricaricando 100 € si ricevono 100 + N % di KY (25 → 120 € = 150 KY). 0 = nessun messaggio.
    'kmoney_bonus_percent' => 25,
    // Compensi della Tasca usati per acquistare (Regolamento 6.2): ogni € di compenso vale 1 + N % di prodotti a listino (25 → 120 € = 150 €).
    'tasca_purchase_enabled' => true,
    'tasca_bonus_percent' => 25,
    // Prelievo minimo dei KY (KMoney) della Tasca: i KY non hanno trattenute né commissioni, si pagano a mano in KMoney.
    'ky_min_withdrawal' => 15,
    // Avvio del portale (ora italiana): prelievi, ricevute e statini precedenti vengono da un altro sistema. Li vede solo l'amministrazione e i prelievi non si conteggiano né si pagano da qui.
    'tasca_started_on' => '2026-10-16',
    // Metodi di pagamento offerti nel checkout (modificabili da Negozio → Pagamenti e spedizioni)
    'payments' => ['card' => true, 'transfer' => true, 'kmoney' => true],
    'bank_transfer_instructions' => env('LAMESS_BANK_INSTRUCTIONS', 'IBAN da configurare — causale: numero ordine'),
    'recalc_on_payment' => true,                                  // dopo ogni pagamento aggiorna subito clienti e qualifiche (senza aspettare il ricalcolo notturno)
    'auto_open_period' => true,                                   // apre il periodo del mese al primo pagamento
    'private_document' => env('LAMESS_PRIVATE_DOCUMENT', 'invoice'), // invoice | receipt per i privati
    'invoice_sink_driver' => env('LAMESS_INVOICE_SINK', 'fake'),  // fake | file | mail
    'invoice_prefix' => 'FT',
    'credit_note_prefix' => 'NC',
    'return_window_days' => 14,                    // giorni dalla consegna per chiedere un reso
    'order_prefix' => 'ORD',
    // Abbonamento e spedizione gratuita sugli ordini ripetitivi (RF-A01, RF-A03). Modificabili da Impostazioni di sistema.
    'orders' => [
        'admin_mail_to' => env('LAMESS_ORDINI_MAIL_TO', 'ordini@lamèss.it'), // destinatari dell'avviso «Nuovo ordine» (virgole); vuoto = utenti admin e super admin
        'admin_mail_cc' => env('LAMESS_ORDINI_MAIL_CC', 'katiarossi@lamèss.it'), // in copia (virgole)
        'admin_mail_bcc' => env('LAMESS_ORDINI_MAIL_BCC', 'knmkosmos@gmail.com'), // in copia nascosta (virgole)
        'auto_deliver_days' => 7, // ordini spediti da questi giorni diventano «consegnato» da soli (lamess:consegne, ogni giorno 07:00); 0 = spento
        // Avvisi email sulla vita dell'ordine (OrderNotifier), uno per uno da Impostazioni → Email; comunque bloccati se mail_enabled è spento
        'notify' => [
            'processing' => true,           // cliente: ordine in preparazione
            'delivered' => true,            // cliente: ordine consegnato (con scadenza per il reso)
            'cancelled' => true,            // cliente: ordine non pagato annullato
            'payment_failed' => true,       // cliente: carta rifiutata su un ordine singolo, con link per riprovare
            'return_received' => true,      // cliente: conferma della richiesta di reso
            'return_decision' => true,      // cliente: reso approvato o rifiutato
            'refund_done' => true,          // cliente: rimborso eseguito
            'admin_return_request' => true, // amministrazione: nuova richiesta di reso
            'admin_dispute' => true,        // amministrazione: contestazione del pagamento su Stripe
            'consultant_order' => true,     // incaricato: un suo cliente ha pagato un ordine
        ],
    ],
    'subscription' => [
        'monthly_enabled' => true,   // il cliente può attivare l'abbonamento mensile (nuove sottoscrizioni; quelli già attivi proseguono)
        'bimonthly_enabled' => true, // il cliente può attivare l'abbonamento bimestrale
        'retry_days' => [1, 3, 5], // giorni di attesa dopo il 1°, 2°, 3° addebito fallito (l'ultimo valore vale per i successivi); un numero solo = sempre uguale
        'reminder_days' => 7,      // giorni prima dell'addebito in cui parte il promemoria al cliente (0 = nessun promemoria)
        'max_retries' => 4,        // addebiti falliti dopo i quali l'abbonamento va in pausa (1° addebito + 3 nuovi tentativi)
        'card_expiry_days' => 30,  // avviso al cliente quando la carta salvata scade entro questi giorni o prima del prossimo addebito (0 = nessun avviso)
        'notify_admin_paid' => true, // email all'amministrazione (destinatari dell'avviso ordini) a ogni addebito riuscito: pacco da spedire
        'admin_mail_to' => env('LAMESS_ABBONAMENTI_MAIL_TO', ''), // destinatari del riepilogo giornaliero (virgole); vuoto = utenti admin e super admin
        'max_skip_ahead_months' => 3, // il cliente può saltare mesi finché il prossimo addebito non supera questo orizzonte
    ],
    // OPEN-41: a chi si può ordinare "per conto di" in un ordine multiplo (clienti assegnati e incaricati diretti)
    // Spento di default (nascosto dal carrello): il codice resta e si riaccende con LAMESS_ORDER_FOR_OTHERS=true
    'order_for_others' => (bool) env('LAMESS_ORDER_FOR_OTHERS', false),
    // Ricevute provvigionali e trattenute (Reg. 5.1). VALORI PROVVISORI: vanno validati col commercialista prima dell'uso.
    // Spenti di default: finché sono spenti il bonifico è pari al lordo e non si emettono ricevute.
    // Cessione account (Reg. 9.1) ed eredi (Reg. 9.2)
    'transfer_fee' => env('LAMESS_TRANSFER_FEE', '50.00'),
    'inheritance_limbo_days' => (int) env('LAMESS_INHERITANCE_LIMBO_DAYS', 180), // oltre, senza subentro, l'account cessa

    'content' => [
        // se la filigrana non riesce (es. PDF compresso) il file esce comunque, e il registro dei download lo segnala
        'watermark_fail_open' => (bool) env('LAMESS_WATERMARK_FAIL_OPEN', true),
    ],

    'fiscal' => [
        'receipts_enabled' => (bool) env('LAMESS_RECEIPTS_ENABLED', false),
        'withholding_enabled' => (bool) env('LAMESS_WITHHOLDING_ENABLED', false),
        'withholding_pct' => env('LAMESS_WITHHOLDING_PCT', '23'),          // aliquota della ritenuta d'acconto
        'taxable_pct' => env('LAMESS_TAXABLE_PCT', '78'),                  // quota imponibile delle provvigioni IVD (ritenuta e base INPS)
        'inps_enabled' => (bool) env('LAMESS_INPS_ENABLED', false),
        'inps_threshold' => env('LAMESS_INPS_THRESHOLD', '5000'),          // soglia annua di provvigioni oltre la quale scatta la Gestione Separata
        'inps_rate' => env('LAMESS_INPS_RATE', '33.72'),                   // aliquota contributiva complessiva (PROVVISORIA)
        'inps_worker_share' => env('LAMESS_INPS_WORKER_SHARE', '33.33'),   // quota del contributo a carico dell'incaricato (il resto è del Consorzio)
        'bank_fee' => env('LAMESS_BANK_FEE', '0.00'),                      // commissione trattenuta sui prelievi su richiesta (eliminata il 15/10/2026)
    ],
    // Reg. 5.2: giorni dalla pubblicazione dell'estratto conto per un reclamo circostanziato; poi accettazione tacita
    'dispute_days' => (int) env('LAMESS_DISPUTE_DAYS', 10),
    // Pubblicare una nuova versione del piano compensi richiede l'approvazione di un secondo amministratore (quattro occhi)
    'plan_four_eyes' => (bool) env('LAMESS_PLAN_FOUR_EYES', true),
    // Chiusura mensile automatica: off | calculate (solo calcolo ufficiale, la revisione e la chiusura restano all'admin) | close (calcola e chiude da sola)
    'period_auto_close' => 'calculate',
    // Data e ora del calcolo mensile delle commissioni: «end» = ultimo giorno del mese, oppure il giorno 1-28 del mese successivo
    'commission_calc_day' => '1',
    'commission_calc_hour' => 1,
    // Bonus di Struttura (piano Incaricati): calcolo settimanale automatico, giorno ISO (1 = lunedì … 7 = domenica) e ora
    'structure_bonus_auto' => false,
    'structure_bonus_weekday' => 1,
    'structure_bonus_hour' => 6,
    // Taglio dei dati del Bonus di Struttura: giorno ISO (1-7) fino a cui si considerano i dati (a fine giornata); 0 = nessun taglio
    'structure_bonus_cutoff_weekday' => 7,
    // Ordine fatto da cliente da chi poi diventa incaricato: vale anche per lui dalla promozione, ma non prima di questa data (i mesi già chiusi non cambiano)
    'carried_client_from' => '2026-12-01',
    // Interruttore «nascondi il vecchio piano di marketing» (PV/PR): nasconde senza cancellare. Modificabile da pannello.
    'legacy_plan_hidden' => (bool) env('LAMESS_LEGACY_PLAN_HIDDEN', true),
    // Bonifici SEPA (pain.001): conto dell'azienda da cui partono i pagamenti agli incaricati
    'sepa' => [
        'debtor_name' => env('LAMESS_SEPA_NAME', ''),
        'debtor_iban' => env('LAMESS_SEPA_IBAN', ''),
        'debtor_bic' => env('LAMESS_SEPA_BIC', ''),
    ],
    // Avvisi email ai INCARICATI (mai ai clienti), comunque bloccati se mail_enabled è spento
    'notify_statement_ready' => true,
    'notify_payout_paid' => true,
    'seller' => [
        'name' => env('LAMESS_SELLER_NAME', 'Lamèss — ragione sociale da configurare'),
        'vat_number' => env('LAMESS_SELLER_VAT', ''),
        'address' => env('LAMESS_SELLER_ADDRESS', ''),
        'email' => env('LAMESS_SELLER_EMAIL', ''),
        // dati anagrafici richiesti dalla fattura elettronica
        'tax_code' => env('LAMESS_SELLER_TAX_CODE', ''),
        'zip' => env('LAMESS_SELLER_ZIP', ''),
        'city' => env('LAMESS_SELLER_CITY', ''),
        'province' => env('LAMESS_SELLER_PROVINCE', ''),
        'regime' => env('LAMESS_SELLER_REGIME', 'RF01'),      // RF01 ordinario, RF19 forfettario…
    ],
    'sdi' => [
        'mail_to' => env('LAMESS_SDI_MAIL_TO', ''),           // destinatario del driver «mail»
        'send_mode' => env('LAMESS_SDI_SEND_MODE', 'immediate'), // immediate = subito all'emissione | batch = in blocco (pulsante o 1° del mese)
    ],
    // Altri domini con cui il sito risponde (oltre ad APP_URL e alla variante con/senza «www.»), separati da virgola
    'extra_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('LAMESS_EXTRA_HOSTS', ''))))),
    // Le nuove password si controllano anche contro l'elenco pubblico delle password già violate (servizio Have I Been Pwned: parte solo un pezzo dell'impronta, mai la password)
    'password_leak_check' => env('LAMESS_PASSWORD_LEAK_CHECK', env('APP_ENV') !== 'testing'),
    // Copia cifrata del backup fuori dal server: spazio compatibile S3 (es. Backblaze B2). Senza questi cinque valori la copia esterna resta spenta.
    'offsite_backup' => [
        'endpoint' => env('LAMESS_BACKUP_ENDPOINT', ''),      // es. https://s3.eu-central-003.backblazeb2.com
        'bucket' => env('LAMESS_BACKUP_BUCKET', ''),
        'key_id' => env('LAMESS_BACKUP_KEY_ID', ''),
        'key_secret' => env('LAMESS_BACKUP_KEY_SECRET', ''),
        'password' => env('LAMESS_BACKUP_PASSWORD', ''),      // apre gli archivi: va conservata anche fuori dal server
    ],
    // Lamèss Point: mappa pubblica /lamess-point (Leaflet, file in public/vendor/leaflet). Le «tessere» della mappa sono
    // quelle gratuite di OpenStreetMap; per cambiare fornitore basta cambiare indirizzo e attribuzione.
    'points' => [
        'tiles_url' => env('LAMESS_MAPPA_TILES', 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png'),
        'tiles_attribution' => env('LAMESS_MAPPA_ATTRIBUZIONE', '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'),
    ],
];
