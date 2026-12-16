<?php

// Postavke modula Treasury. Poslovne vrijednosti (rezerva, horizont) su u verzionisanim postavkama (App\Domain\Settings\Settings),
// ovdje su samo tehnička pravila koja se ne mijenjaju kroz UI.
return [
    // Valuta konsolidovanog pogleda.
    'consolidation_currency' => 'BAM',

    // Fiksni kursevi (valutni odbor). Sve ostalo dolazi iz fx_rates za datum; bez kursa je „nedostupno“, nikad nula.
    'fixed_rates' => [
        'BAM' => '1',
        'EUR' => '1.95583',
    ],

    // Redoslijed izvora kursa kad za isti datum postoji više izvora.
    'fx_source_priority' => ['cbbh', 'bank_statement', 'manual'],

    // Koliko dana unaprijed stavke ulaze u „Danas za odluku“ pored dospjelih.
    'decision_lookahead_days' => 3,

    // Vremenska zona i početak sedmice za kalendar 13 sedmica.
    'timezone' => 'Europe/Sarajevo',

    // Mjeseci za mjesečni pregled.
    'monthly_horizon_months' => 18,

    // Poslije koliko dana od datuma snimka se mjeri greška prognoze.
    'measure_after_days' => 7,
];
