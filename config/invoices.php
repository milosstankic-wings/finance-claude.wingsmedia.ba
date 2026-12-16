<?php

return [
    // Mogući duplikat: isti partner, iznos u ovom procentu, datum u ovom prozoru (codex 4.1.6)
    'duplicate_amount_tolerance_pct' => '0.5',
    'duplicate_date_window_days' => 7,

    // Decimale za zaokruživanje po valuti (sve podržane valute koriste 2)
    'currency_decimals' => [
        'BAM' => 2,
        'EUR' => 2,
        'USD' => 2,
    ],

    // Preplata se dozvoljava samo uz izričitu oznaku
    'overpayment_note' => 'overpayment',
];
