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
6. Provjera: `https://finance-claude.wingsmedia.ba/up` vraća 200; prijava sa demo nalogom; uključi MFA za direktora.

## 4. Cron
```
* * * * * cd /home/<nalog>/wings-finance/current && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
```
Raspored u `routes/console.php` pokreće red poslova u serijama, mail:poll, treasury:snapshot, backup. Putanju do PHP-a provjeri u Select PHP Version (obično `/usr/local/bin/ea-php83` ili `/opt/cpanel/ea-php83/root/usr/bin/php`).

## 5. Nova verzija
Backup baze (phpMyAdmin → Export ili `mysqldump` kroz cron jednom) → raspakuj novi paket u `releases/<nova>` → `.env` i `storage` simlink/kopija → `php artisan migrate --force` → prebaci `current` → `php artisan optimize`. Rollback: vrati `current` na prethodnu verziju i vrati backup baze ako je migracija mijenjala šemu.

## 6. Zaštita demoa
- Prijava + MFA (TOTP) obavezni; bez javne registracije.
- Cloudflare (kao glavni sajt): proxy uključen, WAF, po mogućnosti Cloudflare Access ispred subdomena.
- `robots.txt` sa `Disallow: /` i `X-Robots-Tag: noindex`.
- Demo nikad ne dobija stvarne tokene mejla ni ERP tajne.

## 7. Backup
Dnevni `mysqldump` + `shared/storage` u arhivu, šifrovanje, prenos van servera (R2/S3) kroz raspored; mjesečni test vraćanja u čistu bazu.
