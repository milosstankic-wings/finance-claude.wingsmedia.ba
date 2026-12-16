# PANTHEON konektor

Mali PowerShell program koji na Windows računaru u firmi (onom koji vidi `SERVER\DATALAB`) svakih 5 minuta čita odobrene poglede u šemi `wf` i šalje potpisane pakete na Wings Finance. Ne instalira ništa, ne piše u PANTHEON, ne otvara portove.

## Postavljanje
1. U SSMS-u na pravoj bazi pokreni `wf-produkcija.sql` (šema i pogledi), pa `wf-korisnik.sql` (korisnik `wings_finance_ro` koji čita samo njih). U drugoj skripti upiši svoju lozinku u red `DECLARE @lozinka`; nikome je ne šalji.
2. Na serveru aplikacije: `php artisan erp:source pantheon` ispisuje tajnu (jednom).
3. Kopiraj folder `connector` na server s bazom, otvori PowerShell kao administrator i pokreni `powershell -ExecutionPolicy Bypass -File postavi.ps1`. Pita za adresu aplikacije, tajnu i lozinku, provjeri čitanje, pošalje prve podatke i napravi zakazani zadatak na 5 minuta. Tajne ostaju u `C:\wings\connector\config.json`, dostupnom samo administratorima i sistemu.
4. Dnevnik rada i greške: `C:\wings\connector\connector.log`.

Probni rad bez slanja: `pantheon-connector.ps1 -DryRun` (paket se upisuje u `last-package.json`, sadrži stvarne podatke: obriši ga poslije).
Svaki pogled mora imati `source_id` (stabilni ID) i `modified_at` (vrijeme izmjene).

## Kako radi
- Po entitetu čita zapise od zadnjeg zapamćenog `modified_at` (`state.json`), u paketima od `batch_size`, dok ne stigne do kraja. Stanje se snima poslije svakog paketa, pa poslije prekida nastavlja gdje je stao.
- Svako čitanje počinje `overlap_minutes` unazad, da se ne preskoči dokument koji se upravo tada snimao. Već poznate zapise aplikacija odbacuje.
- Pogled ne smije vraćati `modified_at` = NULL: takav zapis se nikad ne bi poslao.
- Prazna (NULL) polja se izostavljaju: aplikacija nepoznato ne tumači kao nulu.
- Paket dobija rastući `sequence` i jedinstveni `package_id`; potpis je HMAC-SHA256 nad `timestamp + nonce + tijelo`. Ponovljeno slanje istog paketa ne pravi duplikate.
- Obrisana faktura se u izmjenama ne vidi, pa na svakih `full_list_minutes` ide i spisak svih ID-eva. Faktura koje nema na spisku označava se na Kontrolama i storno potvrđuje čovjek. Ako nedostaje previše faktura odjednom (preko 10 % i više od 5), ništa se ne označava nego se prijavljuje greška pogleda.

## Rezervni put
`php artisan erp:import-file izvoz.csv --entity=partner` uvozi CSV (zaglavlje = nazivi polja, obavezna kolona `source_id`) kroz isti prijem kao konektor.
