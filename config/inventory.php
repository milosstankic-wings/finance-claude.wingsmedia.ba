<?php

// Zalihe: profili uvoza iz fajla. Nazivi kolona se prepoznaju po sinonimima (mala slova, bez dijakritike).
return [
    'dead_stock_days' => 180,   // bez prodaje toliko dana = mrtva zaliha
    'shortage_days' => 30,      // prodaja u posljednjih N dana, a stanje ≤ 0 = nestašica
    'age_buckets' => ['d0_30' => '0–30', 'd31_90' => '31–90', 'd91_180' => '91–180', 'd181_365' => '181–365', 'd366_730' => '366–730', 'd730p' => 'preko 730'],

    // Kolona → sinonimi u zaglavlju fajla (Komoran, Sync, webshop izvozi). Dopunjava se kad stignu stvarni primjeri.
    'columns' => [
        'sku' => ['sku', 'sifra', 'šifra', 'sifra artikla', 'kod', 'code', 'artikal', 'item', 'product code'],
        'ean' => ['ean', 'barkod', 'barcode', 'gtin'],
        'name' => ['naziv', 'name', 'ime', 'opis', 'description', 'product'],
        'brand' => ['brend', 'brand', 'marka'],
        'variant' => ['varijanta', 'variant', 'model'],
        'color' => ['boja', 'color', 'colour'],
        'size' => ['velicina', 'veličina', 'size', 'broj'],
        'collection' => ['kolekcija', 'collection'],
        'season' => ['sezona', 'season'],
        'category' => ['kategorija', 'category', 'grupa'],
        'location' => ['lokacija', 'location', 'magacin', 'skladiste', 'skladište', 'warehouse', 'poslovnica', 'store'],
        'quantity' => ['kolicina', 'količina', 'qty', 'quantity', 'stanje', 'stock', 'kol'],
        'unit_cost' => ['nabavna', 'nabavna cijena', 'cost', 'unit cost', 'nab. cijena', 'cijena nabavna'],
        'currency' => ['valuta', 'currency'],
        'date' => ['datum', 'date', 'datum dokumenta'],
        'kind' => ['vrsta', 'tip', 'type', 'kind', 'dokument'],
        'reference' => ['referenca', 'reference', 'broj dokumenta', 'dokument br', 'broj narudzbe', 'order number', 'order id', 'order', 'narudzba', 'narudžba'],
        'status' => ['status', 'status narudzbe', 'order status'],
        'shipped' => ['otpremljeno', 'isporuceno', 'poslato', 'shipped'],
        'unit_price' => ['cijena', 'cena', 'jedinicna cijena', 'price', 'unit price'],
        'channel' => ['kanal', 'channel', 'prodajni kanal'],
        'to_location' => ['na lokaciju', 'u magacin', 'to location', 'odrediste', 'odredište'],
    ],
    // Status narudžbe kupca u fajlu → status u aplikaciji. Neprepoznat status se prijavljuje, a roba ostaje rezervisana.
    'reservations_max_age_days' => 3, // stariji uvoz narudžbi kupaca: raspoloživo se prijavljuje kao zastarjelo

    'order_statuses' => [
        'open' => ['otvorena', 'otvoreno', 'nova', 'novo', 'na cekanju', 'u obradi', 'u pripremi', 'potvrđena', 'potvrdjena', 'rezervisano', 'placeno', 'pending', 'processing', 'on hold', 'open', 'new', 'paid'],
        'shipped' => ['poslato', 'poslana', 'otpremljeno', 'otpremljena', 'isporuceno', 'isporucena', 'zavrseno', 'zavrsena', 'shipped', 'delivered', 'completed', 'fulfilled'],
        'cancelled' => ['otkazano', 'otkazana', 'stornirano', 'stornirana', 'ponisteno', 'vraceno', 'cancelled', 'canceled', 'refunded', 'failed'],
    ],

    // Vrijednost u koloni „vrsta“ → vrsta kretanja
    'kinds' => [
        'receipt' => ['prijem', 'primka', 'ulaz', 'receipt', 'nabavka', 'purchase'],
        'sale' => ['prodaja', 'racun', 'račun', 'otpremnica', 'izlaz', 'sale', 'order', 'narudzba', 'narudžba'],
        'return' => ['povrat', 'return', 'storno prodaje'],
        'transfer' => ['transfer', 'prenos', 'medjuskladisnica', 'međuskladišnica', 'interni'],
        'adjustment' => ['popis', 'inventura', 'uskladjenje', 'usklađenje', 'adjustment', 'otpis', 'manjak', 'visak', 'višak'],
    ],
];
