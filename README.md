# Wings Finance

Upravljački finansijski sistem za Wings Media d.o.o. Brčko. Specifikacija je u [docs/CODEX.md](docs/CODEX.md), plan u [PLAN.md](PLAN.md), a posljednje stanje u [STATUS.md](STATUS.md).

## Rad s drugog računara

Potrebno: Git, PHP 8.3 ili noviji (ekstenzije `bcmath`, `curl`, `fileinfo`, `gd`, `intl`, `mbstring`, `openssl`, `pdo_sqlite`, `zip`) i Composer.

```powershell
git clone https://github.com/milosstankic-wings/finance-claude.wingsmedia.ba.git wings-finance-claude
cd wings-finance-claude
composer install
copy .env.example .env
php artisan key:generate
New-Item database\database.sqlite -ItemType File
php artisan migrate --seed
php artisan serve
```

Aplikacija je na http://localhost:8000. Demo prijava je opisana u [docs/CPANEL.md](docs/CPANEL.md), korak 5.

Na početku rada pokreni `git pull`, a na kraju `git add -A`, `git commit` i `git push`, da oba računara imaju isto.

## Šta nije u repozitoriju

- `.env`: postavke i tajne. Na svakom računaru se pravi posebno, kopira se iz `.env.example`.
- `database/database.sqlite`: lokalna baza. Demo podatke pravi `php artisan migrate --seed`.
- `samples/private/`: stvarni izvodi i fakture. Prenose se samo ručno, nikad preko Gita.
- `connector/config.json`: tajna PANTHEON konektora.

## Provjera

```powershell
php artisan test
```
