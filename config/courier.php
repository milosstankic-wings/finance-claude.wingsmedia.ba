<?php

// Kuriri: X Express i drugi. Sinonimi kolona dopunjavaju se kad stignu stvarni izvozi.
return [
    // Isključeno odlukom Miloša (16.12.2026): pošiljke i otkup vodi Komoran. Podaci i kod ostaju; COURIER_ENABLED=true vraća modul.
    'enabled' => (bool) env('COURIER_ENABLED', false),
    'couriers' => ['xexpress' => 'X Express'],
    'settlement_days' => 7,  // od isporuke do obračuna (procjena dok nema istorije)
    'payment_days' => 3,     // od obračuna do uplate na račun
    'unremitted_alert_days' => 14, // isporučeno, a bez obračuna duže od toga = kontrola
    'commission_alert_factor' => '1.5', // provizija iznad prosjeka × faktor = neslaganje
    'columns' => [
        'shipment_number' => ['broj posiljke', 'broj pošiljke', 'posiljka', 'pošiljka', 'barkod', 'barcode', 'tracking', 'shipment', 'shipment number', 'awb', 'broj'],
        'reference' => ['referenca', 'reference', 'poziv na broj', 'broj narudzbe', 'broj narudžbe', 'narudzba', 'narudžba', 'faktura', 'broj fakture', 'racun', 'račun', 'order', 'order number'],
        'recipient' => ['primalac', 'primatelj', 'kupac', 'recipient', 'customer', 'naziv primaoca'],
        'cod_amount' => ['otkup', 'otkupnina', 'pouzece', 'pouzeće', 'cod', 'iznos otkupa', 'iznos pouzeca', 'iznos pouzeća', 'naplaceno', 'naplaćeno', 'iznos'],
        'status' => ['status', 'stanje posiljke', 'stanje pošiljke'],
        'shipped_on' => ['datum slanja', 'datum preuzimanja', 'preuzeto', 'poslato', 'shipped', 'datum prijema posiljke', 'datum'],
        'delivered_on' => ['datum isporuke', 'datum dostave', 'isporuceno', 'isporučeno', 'uruceno', 'uručeno', 'delivered'],
        'returned_on' => ['datum povrata', 'vraceno', 'vraćeno', 'returned'],
        'commission' => ['provizija', 'naknada', 'postarina', 'poštarina', 'trosak', 'trošak', 'commission', 'fee'],
        'settlement_number' => ['obracun', 'obračun', 'broj obracuna', 'broj obračuna', 'settlement'],
        'settled_on' => ['datum obracuna', 'datum obračuna', 'datum isplate'],
    ],
    'statuses' => [
        'delivered' => ['isporuceno', 'isporučeno', 'uruceno', 'uručeno', 'dostavljeno', 'delivered', 'naplaceno', 'naplaćeno'],
        'returned' => ['vraceno', 'vraćeno', 'povrat', 'returned', 'odbijeno', 'refused'],
        'lost' => ['izgubljeno', 'lost', 'osteceno', 'oštećeno'],
        'shipped' => ['poslato', 'u tranzitu', 'u dostavi', 'preuzeto', 'shipped', 'in transit', 'out for delivery'],
    ],
];
