# Wings Finance (Claude verzija)

Upravljački finansijski sistem iznad PANTHEON ERP-a za Wings Media d.o.o. Brčko. Jezik koda: engleski identifikatori; jezik UI-ja, poruka, dokumentacije i commit poruka: srpski, ijekavica, latinica.

## Obavezno pročitati
- `docs/CODEX.md`: potpuna specifikacija (faze, pravila, obavezni testovi). Ima prednost nad svim ostalim.
- `docs/ARHITEKTURA.md`: arhitektura, moduli, integracije, matrica automatizacije, otvorena pitanja.
- `PLAN.md`: faze i statusi. `STATUS.md`: stanje na kraju svakog ciklusa.

## Pravila koja se ne krše
- Novac samo kao DECIMAL + valuta (brick/money ili string decimal kroz bcmath). Nikad float.
- Originalni zapisi se ne brišu niti mijenjaju: verzije ili storno.
- Svaki uvoz je idempotentan: hash fajla, jedinstveni ključevi, transakcije baze.
- Nedostupno nije nula. Nepoznato polje ostaje null i označava se, nikad izmišljena vrijednost.
- Podrazumijevano zabrani pristup; ista pravila za UI, API, izvoz, pretragu i kasniji MCP.
- Ne piši u ERP, ne izvršavaj plaćanja, ne šalji dokumente van firme, ne povezuj produkciju bez izričitog naloga.
- Stvarni bankovni izvodi i fakture nikad ne idu u repozitorij: lokalno u `samples/private/` (ignorisan). Testovi koriste sintetičke fixture u `tests/Fixtures/`.
- U logove ne idu OCR tekst, plate, tajne ni puni brojevi računa.
- Bez dugmadi za neimplementirane funkcije.

## Lokalno okruženje (ovaj računar)
- PHP: `D:\dev\php83\php.exe` (8.3), Composer: `php D:\dev\composer.phar`, Poppler: `D:\dev\poppler\poppler-26.09.0`, MySQL 8 u `D:\dev\mysql80` (nije pokrenut; lokalno razvijamo na SQLite, integracioni testovi i demo na MySQL).
- Pokretanje: `php artisan serve`; testovi: `php artisan test`.
- Produkcija/demo: cPanel, bez Docker-a, bez trajnog procesa, cron pokreće red poslova (vidi `docs/CPANEL.md` kad nastane).

## Stil
- Laravel konvencije, tanki kontroleri, poslovna pravila u `app/Domain/*` servisima koje dijele UI, API i uvozi.
- Testovi uz svaku poslovnu funkciju; obavezni scenariji iz CODEX.md odjeljak 8 imaju imenovane testove.
