# Demo na cPanelu: finance-claude.wingsmedia.ba

Bez SSH pristupa sve ide kroz cPanel u pregledniku. Produkcija nikad ne ide na isti nalog kao webshop (codex 2); za demo sa sintetičkim podacima to je prihvatljivo uz zaštitu prijavom i MFA.

## 1. Provjera hostinga (prije instalacije)
- Softver → **Select PHP Version** (ili MultiPHP): PHP 8.3 ili noviji; ekstenzije: bcmath, intl, mbstring, pdo_mysql, gd, zip, fileinfo, sodium, curl, openssl.
- **MySQL Databases**: moguće napraviti bazu i korisnika.
- **Cron Jobs**: dostupni.
- **Domains / Subdomains**: subdomen `finance-claude.wingsmedia.ba` sa podesivim document rootom.
- Prostor: barem 2 GB slobodno; `max_execution_time` ≥ 120 s, `memory_limit` ≥ 256 MB, `upload_max_filesize` ≥ 32 MB (podesivo u Select PHP Version → Options).
- Zapiši rezultat u STATUS.md (šta nedostaje blokira šta).

## 2. Struktura
```
/home/<nalog>/wings-finance/          ← aplikacija (van public_html)
    releases/<verzija>/               ← raspakovani paket
    current -> releases/<verzija>     ← simlink (ili kopija ako simlink nije dozvoljen)
    shared/.env                       ← tajne, van paketa
    shared/storage/                   ← fajlovi, logovi, privatni dokumenti
/home/<nalog>/finance-claude.wingsmedia.ba  ← document root subdomena = SAMO sadržaj current/public
```
Ako cPanel ne dozvoljava document root van `public_html`, subdomen se usmjeri na `public_html/finance-claude` i tamo se stavi samo `public/` sa prepravljenim `index.php` (putanje do `../../wings-finance/current/vendor/autoload.php` i `bootstrap/app.php`).

## 3. Prvi deploy
1. GitHub → Actions → posljednji uspješan CI → artefakt `wings-finance-package` (zip sa `vendor/`, bez `.env`).
2. cPanel → File Manager → Upload u `wings-finance/releases/`, Extract.
3. `shared/.env`: kopija `.env.example` sa `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://finance-claude.wingsmedia.ba`, `APP_KEY` (generisan lokalno: `php artisan key:generate --show`), `DB_*` iz MySQL Databases, `SESSION_SECURE_COOKIE=true`, `QUEUE_CONNECTION=database`, `LOG_LEVEL=warning`. U release folderu napravi simlink `.env -> ../../shared/.env` (File Manager nema simlink; alternativa: cron „jednom“ komanda `ln -s`, ili kopija fajla, pa pri svakoj promjeni ažurirati).
4. Document root subdomena → `current/public`.
5. Migracije i seed (demo baza, sintetički podaci) preko cron „jednom“ unosa ili Terminal ikone u cPanelu ako postoji:
   `cd ~/wings-finance/current && php artisan migrate --force && php artisan db:seed --force`
   Seed pravi demo naloge (`milos@demo.local`, `ena@demo.local`, `knjigovodja@demo.local` …, lozinka `demo1234`, promijeniti odmah), banke i izvode, fakture, plan, zalihe (Komoran demo) iz `database/seeders/data`. Seed je idempotentan: ponovno pokretanje ne duplira.
   Zatim `php artisan optimize` (config, route i view keš) i `php artisan storage:unlink` nije potreban: privatni dokumenti se ne služe direktno.
6. Provjera: `https://finance-claude.wingsmedia.ba/up` vraća 200; prijava sa demo nalogom; uključi MFA za direktora.

## 4. Cron
```
* * * * * cd /home/<nalog>/wings-finance/current && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
```
Raspored u `routes/console.php`: red poslova u serijama svakih 5 min (`queue:work --stop-when-empty --max-time=240`), OCR svakih 5 min, prijem mejla svakih 10 min (tek kad je `MAIL_INGEST_DRIVER=graph`), uparivanje u 06:10, porezi 06:20, presjek plana 06:30 (Europe/Sarajevo). Nema trajnog procesa. Putanju do PHP-a provjeri u Select PHP Version (obično `/usr/local/bin/ea-php83` ili `/opt/cpanel/ea-php83/root/usr/bin/php`).

## 5. Nova verzija
Backup baze (phpMyAdmin → Export ili `mysqldump` kroz cron jednom) → raspakuj novi paket u `releases/<nova>` → `.env` i `storage` simlink/kopija → `php artisan migrate --force` → prebaci `current` → `php artisan optimize`. Rollback: vrati `current` na prethodnu verziju i vrati backup baze ako je migracija mijenjala šemu.

## 6. Zaštita demoa
- Prijava + MFA (TOTP) obavezni; bez javne registracije.
- Cloudflare (kao glavni sajt): proxy uključen, WAF, po mogućnosti Cloudflare Access ispred subdomena.
- `robots.txt` sa `Disallow: /` i `X-Robots-Tag: noindex`.
- Demo nikad ne dobija stvarne tokene mejla ni ERP tajne.

## 7. Backup
SQLite instalacije (novac, demo): `php artisan db:backup` svaki dan u 05:30 pravi provjerenu kopiju u `storage/app/backups` (14 posljednjih + prva u mjesecu, godinu dana). Neuspjeh se vidi u Kontrolama. Vraćanje: zaustavi cron, sačuvaj trenutnu bazu pod drugim imenom, kopiraj izabranu kopiju na `database/database.sqlite` (ukloni `-wal` i `-shm`), `php artisan optimize`. Kopija je na istom serveru i ne sadrži originalne PDF-ove iz `storage/app`; šifrovana kopija van servera još čeka izbor mjesta.

MySQL:
Dnevni `mysqldump` + `shared/storage` u arhivu, šifrovanje, prenos van servera (R2/S3) kroz raspored; mjesečni test vraćanja u čistu bazu.

## 8. Provjereno prije deploya (16.12.2026)
- Migracije i cijela test suita prolaze na MySQL 8.0 (lokalno `D:\dev\mysql80`, baza `wings_test`, utf8mb4). Razlike prema SQLite-u koje su ispravljene: redoslijed brisanja indeksa uz strani ključ u `2026_12_16_2A0001_banking_statement_versions`; `statements.statement_number` proširen na 60 znakova (`2026_12_16_800001`), jer CSV izvoz daje broj od 25 znakova koji je SQLite prećutno primao.
- `public/robots.txt` zabranjuje indeksiranje; `/up` je provjera zdravlja bez prijave.
- Font Klarna Greek: aplikacija ga učitava sa wingsmedia.ba, što preglednik blokira (CORS). Na demou ga treba kopirati u `public/fonts/` (čeka odobrenje Miloša) i promijeniti `@font-face` u `public/css/app.css`; dotad je u upotrebi sistemski zamjenski font.
- Paket iz GitHub Actions (`wings-finance-package`) ne sadrži `tests/`, `samples/`, `.env` ni privatne fajlove; demo podaci su u `database/seeders/data` (sintetički).

## 9. Kontrolna lista prvog pokretanja demoa
1. `/up` vraća 200.
2. Prijava kao `milos@demo.local`, promjena lozinke, uključen TOTP.
3. Danas: tri računa s izvodima, plan 13 sedmica s rezervom 60.000 KM, kontrole bez crvenih stavki osim namjerno ostavljenih demo primjera (izvod na provjeri, šifra zaliha bez mapiranja, pošiljka bez fakture).
4. Fakture → učitaj PDF iz `samples/` (sintetički) → OCR red obrađen kroz cron u roku 5 minuta.
5. Izvoz CSV s ekrana Naplata radi; marketing nalog ne vidi plate ni preko `/plan?export=csv`.

## 10. Stvarno stanje demoa (16.12.2026)
Demo je postavljen jednostavnije nego u §2: aplikacija je direktno u `~/wings-finance`, document root poddomena je `~/wings-finance/public`, baza je SQLite (`database/database.sqlite`). Cron: `schedule:run` svake minute.

Nova verzija, kroz File Manager i Terminal:
1. Upload paketa u `~/wings-finance`.
2. `cp -p database/database.sqlite database/prije-$(date +%Y%m%d%H%M).sqlite`
3. Raspakuj preko postojećeg. Paket ne smije sadržati `.env`, `database/database.sqlite`, `storage/` ni `public/.htaccess` (cPanel u njega dopisuje PHP podešavanja).
4. `php artisan optimize:clear` (stari keš konfiguracije ne vidi nove postavke), `php artisan migrate --force`, po potrebi samo novi demo seeder (`php artisan db:seed --class=… --force`), zatim `php artisan optimize`.
5. Ako su mijenjana pravila za vrste transakcija: `php artisan banking:reclassify`.
6. Provjeri `/up`, prijavu i ekrane koji su mijenjani.

PHP verzija se ne mijenja: dijele je webshopovi na istom nalogu.

U `.env` demoa stoji `APP_DEMO=true` (oznaka u podnožju); bez toga podnožje ne piše da je demo.

## 11. Prava aplikacija
Poseban hosting nalog (ne onaj s webshopovima), prazna baza, `APP_DEMO=false`, bez `db:seed`.
1. Isti koraci kao §3 i §4, ali umjesto seeda: `php artisan migrate --force`, zatim `php artisan app:setup` (firma, direktor, uloge). Komanda odbija bazu u kojoj već ima podataka.
2. `php artisan banking:add-account` za svaki račun: broj, dozvoljeni minus, stanje na dan presjeka.
3. `php artisan erp:source pantheon` ispiše tajnu za konektor (`connector/README.md`).
4. Dnevna kopija baze van servera prije prvih pravih podataka.

### Stvarno stanje prave aplikacije (17.12.2026)
Odluka Miloša 16.12.2026: `novac.wingsmedia.ba` je na postojećem cPanel nalogu, iako je preporučen poseban. Preostali rizik: kompromitovan webshop na istom nalogu može čitati fajlove aplikacije; prava na fajlovima to ne sprečavaju, jer sve radi pod istim korisnikom.
- Folder `~/wings-novac`, document root `~/wings-novac/public`, SQLite u WAL režimu, `.env` i baza 600, sve osim `public` zatvoreno za druge korisnike. Cron svake minute.
- `vendor/` je kopiran s demoa (isti `composer.lock`). Pri nadogradnji važi §10, u `~/wings-novac`, bez ijednog seedera.
- U WAL režimu se baza ne kopira sa `cp` dok aplikacija radi: koristi `sqlite3 database/database.sqlite ".backup 'kopija.sqlite'"`.

### Izvodi iz mejla (17.12.2026)
Hotmail preusmjerava mejlove banaka na `izvodi@novac.wingsmedia.ba`. Adresa nije nalog s lozinkom, nego prosljeđivač na skriptu `connector/primi-mejl.sh`, koja poruku snimi u `storage/app/mail/<domena>/<ime>/new`; `mail:ingest` je čita svakih 10 minuta.
- `.env`: `MAIL_INGEST_DRIVER=maildir`, `MAIL_INGEST_MAILDIR_ROOT=<putanja>/storage/app/mail`, `MAIL_INGEST_MAILBOXES=izvodi@novac.wingsmedia.ba`, `MAIL_INGEST_BANK_SENDERS=izvodi@asabanka.ba,homebank@nlb-rs.ba,nlb_banka@nlb.ba`.
- Samo ovi pošiljaoci prolaze. NLB Sarajevo šalje sa NLB_Banka@nlb.ba na firmin Gmail, odakle ih filter prosljeđuje na istu adresu. Gmail pri dodavanju adrese šalje poruku s brojem za potvrdu; ona stigne ovdje kao „ostalo“, a broj je u naslovu (`mail_messages.subject`) ili u samoj poruci u folderu `new`.
- `no-replay@nlb-rs.ba` („Pregled POS transakcija“, xlsx) se ne prosljeđuje: iste prodaje su na izvodu od narednog dana, a aplikacija taj format još ne čita.
