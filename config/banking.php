<?php

return [
    // Putanja do pdftotext (poppler/xpdf). null = ne koristi se; vlastiti ekstraktor i pdfparser rade bez njega.
    'pdftotext_path' => env('BANKING_PDFTOTEXT_PATH'),

    // Fiksni kursevi prema KM: BAM je vezan za EUR. Ostale valute iz tabele fx_rates ili iz KM protivvrijednosti na izvodu.
    'fixed_rates_to_bam' => [
        'EUR' => '1.95583',
    ],

    // Uparivanje vlastitih transfera: dozvoljena razlika u danima između odliva i priliva.
    'transfer_match_days' => 2,

    // Konverzija: dozvoljeno odstupanje iznosa od fiksnog kursa (EUR) u procentima, za prepoznavanje bez opisa.
    'fx_conversion_tolerance_pct' => '1.5',

    // Ključne riječi za klasifikaciju transakcija po opisu (mala slova, bez dijakritike).
    'classification_keywords' => [
        'loan_drawdown' => ['isplata kredita', 'plasman kredita', 'pustanje kredita', 'povlacenje kredita', 'koristenje kredita', 'odobreni kredit'],
        'loan_principal' => ['otplata kredita', 'glavnic', 'rata kredita', 'anuitet', 'uplata na osnovni konto za kredit', 'otplata glavnice'],
        'interest' => ['kamat'],
        'fee' => ['naknad', 'provizij', 'troskov', 'trosak', 'odrzavanje racuna', 'clanarina'],
        'fx_conversion' => ['konverz', 'kupovina deviz', 'prodaja deviz', 'kupoprodaja', 'otkup deviz'],
        'internal_transfer' => ['prenos na vlastiti', 'prenos sredstava', 'prijenos sredstava', 'interni prenos', 'vlastiti racun'],
        'owner' => ['isplata dobiti', 'dividend', 'vlasnik', 'pozajmica vlasnik'],
        'fx_revaluation' => ['kursn', 'obracun kursnih razlika', 'tecajn'],
    ],
];
