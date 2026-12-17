<?php

// Prijem izvoda i faktura iz odobrenih sandučadi (Microsoft 365 preko Grapha). Isključeno dok nema ključeva (docs/M365.md).
return [
    'driver' => env('MAIL_INGEST_DRIVER', 'none'), // none | graph | maildir
    // maildir: sandučad na istom hostingu (cPanel: /home/<nalog>/mail), čita se s diska bez lozinke
    'maildir_root' => env('MAIL_INGEST_MAILDIR_ROOT', ''),
    'mailboxes' => array_values(array_filter(array_map('trim', explode(',', (string) env('MAIL_INGEST_MAILBOXES', ''))))),
    'graph' => [
        'tenant_id' => env('MS_GRAPH_TENANT_ID'),
        'client_id' => env('MS_GRAPH_CLIENT_ID'),
        'client_secret' => env('MS_GRAPH_CLIENT_SECRET'),
        'base_url' => env('MS_GRAPH_BASE_URL', 'https://graph.microsoft.com/v1.0'),
        'timeout' => 30,
    ],
    'lookback_days' => (int) env('MAIL_INGEST_LOOKBACK_DAYS', 14), // koliko unazad pri prvom pokretanju
    'max_attachment_mb' => 20,
    'attachment_extensions' => ['pdf', 'csv', 'xlsx', 'xls', 'txt', 'jpg', 'jpeg', 'png'],

    // Klasifikacija: pošiljaoci banaka (adrese ili domeni) → izvod. Miloš dopunjava stvarnim adresama.
    'bank_senders' => array_values(array_filter(array_map('trim', explode(',', (string) env('MAIL_INGEST_BANK_SENDERS', 'nlb-rs.ba,nlb.ba,asabanka.ba'))))),
    // NLB s iste adrese šalje i izvještaj o okvirnom kreditu i CMS pregled kartica: nisu izvodi, samo se evidentiraju
    'ignored_subjects' => ['izvestaj po ugovoru', 'izvještaj po ugovoru', 'cms izv'],
    'statement_keywords' => ['izvod', 'statement', 'izvještaj o prometu', 'promet po računu'],
    'invoice_keywords' => ['faktura', 'fakture', 'račun', 'racun', 'invoice', 'predračun', 'predracun', 'proforma'],
    // Sandučad čiji je cijeli sadržaj jedne vrste (ime sandučeta → klasifikacija)
    'mailbox_classification' => [
        'izvodi' => 'statement',
        'fakture' => 'invoice',
    ],
];
