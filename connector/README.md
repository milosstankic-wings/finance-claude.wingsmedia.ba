# PANTHEON konektor

Mali PowerShell program koji na Windows računaru u firmi (onom koji vidi `SERVER\DATALAB`) svakih 15 minuta čita odobrene poglede u šemi `wf` i šalje potpisane pakete na Wings Finance. Ne instalira ništa, ne piše u PANTHEON, ne otvara portove.

## Postavljanje
1. Na serveru aplikacije: `php artisan erp:source pantheon` ispisuje tajnu (jednom). Upiši je u `config.json`.
2. Kopiraj `config.example.json` u `config.json`, upiši lozinku SQL korisnika `wings_finance_ro` (samo SELECT na šemi `wf`, vidi docs/PANTHEON.md).
3. Svaki pogled mora imati kolone `source_id` (stabilni ID), `modified_at` (vrijeme izmjene) i po mogućnosti `source_version` (rowversion). Ostale kolone su polja po mapi iz docs/PANTHEON.md; definicije pogleda nastaju nakon istraživanja šeme.
4. Probni rad bez slanja: `powershell -ExecutionPolicy Bypass -File pantheon-connector.ps1 -DryRun` (paket se upisuje u `last-package.json`).
5. Zakazani zadatak (Task Scheduler): svakih 15 minuta, `powershell -ExecutionPolicy Bypass -File C:\wings\connector\pantheon-connector.ps1`, pod nalogom koji ima pravo čitanja; folder `C:\wings\connector` dostupan samo tom nalogu i administratoru.

## Kako radi
- Po entitetu čita zapise od zadnjeg zapamćenog `modified_at` (`state.json`), u paketima od `batch_size`, dok ne stigne do kraja. Stanje se snima poslije svakog paketa, pa poslije prekida nastavlja gdje je stao.
- Svako čitanje počinje `overlap_minutes` unazad, da se ne preskoči dokument koji se upravo tada snimao. Već poznate zapise aplikacija odbacuje.
- Pogled ne smije vraćati `modified_at` = NULL: takav zapis se nikad ne bi poslao.
- Prazna (NULL) polja se izostavljaju: aplikacija nepoznato ne tumači kao nulu.
- Paket dobija rastući `sequence` i jedinstveni `package_id`; potpis je HMAC-SHA256 nad `timestamp + nonce + tijelo`. Ponovljeno slanje istog paketa ne pravi duplikate.
- Ako nema pouzdane oznake promjene u nekom pogledu, aplikacija periodično poredi kontrolne zbirove (faza 1b).

## Rezervni put
`php artisan erp:import-file izvoz.csv --entity=partner` uvozi CSV (zaglavlje = nazivi polja, obavezna kolona `source_id`) kroz isti prijem kao konektor.
