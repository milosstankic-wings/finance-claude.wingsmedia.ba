# Wings Finance | Arhitektura (prijedlog v0.1, 16.12.2026)

Dopuna uz WINGS_FINANCE_CODEX.md. Status: prijedlog za potvrdu. Otvorena pitanja su u odjeljku 14; uz svako stoji pretpostavka s kojom krećem ako odgovor izostane. Ništa od integracija nije provjereno na stvarnim sistemima Wings Medije: za PANTHEON i banke navodim mogućnosti, ne potvrđene činjenice.

## 1. Principi

1. PANTHEON je knjigovodstvena istina, banka je istina o izvršenju, Wings Finance je upravljački sloj iznad njih: planovi, odobrenja, dokumenti, simulacije. Nikad ne piše u ERP i ne zamjenjuje knjigovodstvo.
2. Automatski sa kontrolom. Svaki ulaz (mejl, API, fajl, fotografija) prolazi karantin → staging → kontrole → prihvatanje. Prolazak kontrola znači automatsko knjiženje u model, pad znači stavku na ekranu Kontrole s razlogom. Čovjek radi izuzetke, odobrenja i plaćanja.
3. Jedna modularna aplikacija. Poslovna pravila žive u domenskom sloju i dijele ih UI, API, uvozi, radnik i kasniji MCP.
4. Nedostupno nije nula. Svaki prikazani broj ima izvor, datum presjeka i status (ostvareno, potvrđeno, očekivano, procijenjeno).
5. Decimalna aritmetika, verzionisanje umjesto izmjene, storno umjesto brisanja, idempotentnost svakog uvoza, jedinstveni ključevi i transakcije protiv dvostruke obrade.

## 2. Tehnološki izbori

| Sloj | Izbor | Razlog |
|---|---|---|
| Backend | PHP 8.3+, Laravel (aktuelna podržana verzija, zaključana u composer.lock) | Codex 2; radi na cPanelu bez trajnog procesa |
| UI | Blade + Alpine.js + Tailwind, Vite build lokalno ili u CI, gotovi asseti u paketu | Server ne mora imati Node; telefon za unos, desktop za poređenje |
| Baza | MySQL 8 / MariaDB 10.6+, novac kao DECIMAL(18,4) + valuta, biblioteka brick/money | Bez float-a za novac |
| Autentikacija | Laravel Fortify (prijava, TOTP MFA, bez registracije), Sanctum tokeni za API/radnik/MCP | Codex 3 |
| Prava | spatie/laravel-permission za uloge + Laravel Policies za radnju/organizaciju/dokument/sektor + maskiranje polja u resursima | Podrazumijevano zabrani, ista pravila za UI, API, izvoz, AI |
| Revizija | vlastita tabela audit_log (korisnik, radnja, stara i nova vrijednost, razlog, IP) | Codex 3 |
| Red poslova | Laravel database queue; cron svake minute pokreće `schedule:run`, koji pokreće ograničene serije `queue:work --max-time=55` uz zaključavanje | Bez daemon procesa na hostingu |
| Fajlovi | privatni disk van public_html, nasumični ključevi, SHA-256, pristup samo kroz autorizovanu rutu | Codex 4.1 |
| PDF tekst | smalot/pdfparser (čisti PHP); pdftotext ako postoji na serveru | Tekstualni sloj prije OCR-a |
| OCR | interfejs OcrAdapter; implementacije: TesseractLocal (na radniku), TesseractCli (ako hosting ima), Null (ručni unos) | Codex 4.1.2; ručni unos uvijek radi |
| AI ekstrakcija polja | interfejs FieldExtractor; implementacije: Rules (regex/heuristike), ClaudeApi (isključeno dok nema odluke o privatnosti) | Codex 7: aplikacija radi i bez AI-ja |
| Mejl | interfejs MailSource; implementacije: MicrosoftGraph, GmailApi, ImapFallback | Odjeljak 6 |
| ERP | interfejs ErpSource; implementacije: PantheonApi, PantheonSqlConnector (preko paketa), FileImport | Odjeljak 5 |
| Testovi | Pest; SQLite u memoriji za jedinične, MySQL za integracione; obavezni testovi iz codexa 8 kao nazvani scenariji | |
| CI | GitHub Actions: lint, testovi, build asseta, paket za deploy (zip sa vendor/ i public/build) | Codex 2 |

## 3. Pregled sistema

```mermaid
flowchart LR
  subgraph izvori[Izvori]
    NLB[NLB: izvodi e-mailom]
    ASA[ASA: izvodi e-mailom]
    DOB[Dobavljači: fakture e-mailom]
    ENA[Ena: telefon / desktop]
  end
  subgraph lan[Firma, lokalna mreža]
    PAN[(PANTHEON / MS SQL)]
    KON[PANTHEON konektor]
    PAN --> KON
  end
  subgraph host[finance-claude.wingsmedia.ba]
    MAIL[Mail ingest]
    UPL[Upload]
    KAR[Karantin, staging, kontrole]
    DB[(MySQL: domenski model)]
    PLAN[Plan novca, scenariji]
    UI[Blade UI]
    API["API /api/v1"]
    Q[(Red poslova)]
    ERP[ERP ingest]
    MAIL --> KAR
    UPL --> KAR
    KAR --> DB
    ERP --> DB
    DB --> PLAN
    DB --> UI
    DB --> API
    DB <--> Q
  end
  WRK[Privatni OCR radnik]
  NLB --> MAIL
  ASA --> MAIL
  DOB --> MAIL
  ENA --> UPL
  KON -- potpisani inkrementalni paketi, HTTPS --> ERP
  WRK -. preuzima poslove, HTTPS .-> Q
```

Sve strelice prema hostingu su odlazne iz firme ili iz mejla: ništa ne otvara bazu PANTHEON-a prema internetu, radnik nikad ne prima zahtjeve nego ih sam preuzima.

## 4. Moduli

| Modul | Odgovornost | Faza | Referenca |
|---|---|---|---|
| Identity & Access | korisnici, uloge, prava po radnji/organizaciji/dokumentu/sektoru/polju, MFA, sesije, ograničenje pokušaja | 1 | |
| Documents (Inbox) | prijem, karantin, provjera tipa, originali, stranice, verzije, razdvajanje/grupisanje, tipizacija, duplikati | 1 | Dext |
| OCR & Extraction | OCR poslovi, polja s pozicijom i pouzdanošću, mapiranje stavki, red za nepovezane artikle | 1 | Dext |
| Partners | partneri, JIB/PDV ID, računi dobavljača kao verzije uz nezavisnu provjeru promjene | 1 | |
| Obaveze i naplata | fakture, predračuni, avansi i raspodjele, knjižna odobrenja, otvorene stavke, statusi (ApprovalMax), četiri oka | 1 | ApprovalMax |
| Banking | računi, izvodi, transakcije, kontrole salda, vlastiti transferi, konverzije, limiti i krediti | 1 | Float |
| Reconciliation | uparivanje plaćanja i faktura više-prema-više, prijedlozi, pragovi, potvrde | 1 | |
| Treasury / Plan | događaji plana, scenariji, verzije prognoza, kalendar 13 sedmica, „koliko smijem danas“, „Danas za odluku“ | 1 | Float |
| Danas (CEO pogled) | početni ekran iz codexa 4.3 i 9.8 | 1 | Fathom + Float |
| ERP Sync | konektor/API, paketi, mapiranje, kontrolni zbirovi, poređenje s bruto bilansom | 1 (fajl), 1b (API) | |
| Mail Ingest | čitanje odobrenih sandučića, klasifikacija, prilozi → Documents/Banking | 1 | |
| Kontrole | izuzeci, nedostajući podaci, zatvoreni mjeseci, zdravlje integracija, posljednji pouzdani presjek | 1 | |
| Postavke | organizacije, računi, banke, pragovi, rezerve, scenariji, integracije | 1 | |
| Inventory & Purchasing | zalihe, starost, OTB vezan za likvidnost, simulator proforme | 2 | Inventory Planner |
| Kupci i kuriri | starost potraživanja, limiti, obećanja, X Express | 2 | |
| Poreski kalendar | PDV, uvozni PDV, akontacije, podsticaji | 2 | |
| Profitability | brend/artikal/kanal/kupac, POAS i ROAS, waterfall „Dobit postoji, gdje je novac?“ | 3 | TrueProfit, Fathom |
| Odluke i stres-test | zapisnik odluka, scenariji pada prodaje i kašnjenja | 3 | |
| Brain / AI / MCP | dokumenti s pravima, indeks, objašnjenja, MCP samo za čitanje | 4 | |

Navigacija prve verzije ostaje: Danas | Fakture | Banke | Obaveze i naplata | Plan 13 sedmica | Kontrole | Postavke.

## 5. PANTHEON preko API-ja

PANTHEON (Datalab) radi nad MS SQL Serverom. Datalab za novije verzije nudi i API/web servise kao dodatni modul; da li je uključen u licencu Wings Medije i koje objekte izlaže treba provjeriti s Datalab partnerom (pitanje 1). Zato su predviđena dva puta iza istog adaptera, a format paketa koji ulazi u aplikaciju je isti za oba i za uvoz iz fajla.

### 5.1. Put A: zvanični PANTHEON API

- Ako je PANTHEON dostupan preko HTTPS-a (hosting kod Datalaba ili partnera), aplikacija ga poziva direktno iz crona: inkrementalno po vremenu izmjene ili verziji zapisa, samo čitanje.
- Ako je PANTHEON u lokalnoj mreži bez javne adrese, API poziva lokalni konektor (odjeljak 5.3) i gura pakete prema aplikaciji.

### 5.2. Put B: odobreni SQL pogledi

- Datalab partner ili Tarik napravi SQL korisnika samo sa SELECT pravom na posebne poglede (npr. `vw_wf_partneri`, `vw_wf_fakture`, `vw_wf_stavke`, `vw_wf_otvorene_stavke`, `vw_wf_kursevi`, `vw_wf_zakljucani_periodi`). Nazive tabela PANTHEON-a ne pretpostavljamo; pogledi su ugovor između ERP-a i aplikacije i dokumentuju se u docs/PANTHEON.md.
- Svaki pogled mora dati stabilni izvorni ID, vrijeme izmjene ili rowversion i dovoljno kolona za kontrolni zbir. Ako pouzdane oznake promjene nema, konektor periodično poredi kontrolne zbirove po periodu i šalje razlike.

### 5.3. Lokalni konektor

- Mali program na Windows računaru/serveru u firmi (zakazani zadatak, bez stalnog procesa), bez ulaznih portova. Čita inkrement, pakuje JSON (vrsta entiteta, izvorni ID, verzija, vrijeme izmjene, kontrolni zbir, sadržaj), potpisuje HMAC-om uz redni broj i nonce, šalje na `POST /api/v1/erp/packages`.
- Aplikacija provjerava potpis i redoslijed, upisuje paket u `erp_packages` (idempotentno po ID-u paketa), zapise u `erp_records` (jedinstveno po izvor + entitet + izvorni ID + verzija), zatim mapira u domen: partneri, fakture i stavke, otvorene stavke, avansi, prijemi, kursevi, zaključani periodi, mjesečni zbirovi.
- Konflikti: ERP zapis koji odgovara dokumentu već unesenom iz Eninog inboxa (dobavljač + normalizovan broj + godina + tip) spaja se kao „usklađeno s knjigovodstvom“, ne kao nova obaveza. Razlika u iznosu ili datumu ostaje na Kontrolama dok je neko ne riješi.
- Izvještaj zdravlja: vrijeme posljednjeg paketa, broj zapisa, razlike zbirova prema bruto bilansu po mjesecu.

### 5.4. Uvoz iz fajla

Isti ulaz, drugi izvor: izvoz iz PANTHEON-a (XLSX/CSV) prolazi kroz parser koji pravi identične pakete. Služi za start, testove i kao rezerva kad konektor ne radi.

### 5.5. Šta se sinhronizuje

Faza 1: partneri, konta, otvorene stavke kupaca i dobavljača, ulazne i izlazne fakture sa stavkama, avansi, prijemi, kursna lista, zaključani periodi, mjesečni zbirovi bruto bilansa. Faza 2: magacini, zalihe po lokaciji, nabavna vrijednost prodate robe, POS, pouzeća. Faza 3: plate u zbiru, investicije, krediti, rezultat.

## 6. Izvodi automatski iz mejla

### 6.1. Sanduče i prava

- Preporuka: posebno sanduče `izvodi@wingsmedia.ba` (i `fakture@wingsmedia.ba`). Banke se podese da izvode šalju tamo ili pravilo u Miloševom sandučetu prosljeđuje poruke sa adresa banaka. Aplikacija nikad ne čita opštu poštu, samo odobreno sanduče ili folder.
- Microsoft 365: registracija aplikacije u Entra ID, dozvola Mail.Read ograničena politikom pristupa (ApplicationAccessPolicy) na to sanduče, pristup preko Microsoft Grapha. Google Workspace: Gmail API uz delegaciju samo za taj nalog. IMAP ostaje rezerva. Tokeni se čuvaju šifrovano, van repozitorija.

### 6.2. Tok

1. Cron svakih 10 minuta povlači nove poruke: `mail_messages` (Message-ID, pošiljalac, predmet, vrijeme, hash), prilozi u karantin (provjera stvarnog tipa, veličine, broja stranica; antivirus ako je dostupan).
2. Klasifikacija: izvod (pošiljalac banke, predmet, ime fajla, sadržaj sa brojem računa i brojem izvoda), faktura dobavljača, ostalo. Ostalo se evidentira i ne obrađuje dalje.
3. Parser po banci, formatu i verziji (`NlbPdfV1`, `NlbXlsxV1`, `AsaPdfV1`, `AsaCsvV1`, …) pravi normalizovani nacrt izvoda: račun, valuta, broj izvoda, datum, početno i završno stanje, stavke (datum knjiženja i valute, referenca, partner, opis, duguje, potražuje, saldo). Upis u `statements_staging` i `statement_lines_staging` s uvidom u izvorni fajl.
4. Kontrole: početno + potražuje − duguje = završno; zbir stavki = izvod; redni broj = prethodni + 1 i početno = prethodno završno; isti hash ili isti broj izvoda s istim sadržajem = duplikat bez promjene; isti broj s drugim sadržajem = provjera. Greške se ne popravljaju lažnim stavkama.
5. Prolazak: izvod i transakcije prelaze u stvarne tabele, status računa se ažurira, datum posljednjeg izvoda na Danas. Pad: stavka na Kontrolama s razlogom i linkom na fajl; ručno potvrđivanje nakon pregleda.
6. Automatsko uparivanje: vlastiti transferi na obje strane, konverzije i naknade, poznate ponavljajuće stavke po pravilima, uplate i isplate prema fakturama (referenca + partner + valuta + iznos → automatski; djelimično poklapanje → prijedlog za potvrdu).
7. Ako izvod izostane duže od očekivane dinamike po računu, Danas prikazuje upozorenje i datum posljednjeg pouzdanog presjeka.

### 6.3. Fakture iz istog kanala

Fakture dobavljača koje stignu na `fakture@` automatski ulaze u Enin inbox kao dokumenti: tekstualni sloj PDF-a, OCR po potrebi, prijedlog polja, duplikati. Ena samo potvrđuje. Cilj je da potvrda poznatog dobavljača s visokom pouzdanošću bude jedan klik.

### 6.4. Ako banka ne šalje izvode mejlom

Ostaje ručni masovni uvoz (prevlačenje više fajlova) i kasnije preuzimanje iz e-bankinga ako banka to nudi preko servisa. Ovo je pitanje 7.

## 7. Tok fakture i obaveze

Statusi (codex 9.6): Zaprimljeno → Prepoznato → Provjereno → Čeka odobrenje → Odobreno → Planirano plaćanje → Djelimično plaćeno → Plaćeno → Usklađeno sa knjigovodstvom; bočno Odbijeno, Duplikat, Stornirano. Svaki prelaz bilježi ko, kada i zašto. Osoba koja je unijela ili potvrdila ne može odobriti isti dokument. Istovremena potvrda dvije osobe rješava se optimističkim zaključavanjem (kolona verzije) i jedinstvenim ključevima, pa drugi pokušaj dobija grešku, ne duplikat. Plaćeno nastaje samo iz povezane bankovne transakcije ili dokumentovane gotovine. Avansi i konačne fakture se vezuju preko raspodjela, tako da primjer iz codexa (10.000 predračun, 3.000 avans, 10.000 konačna, 2.000 uplata → 5.000 otvoreno) prolazi kao test.

## 8. Plan novca (Treasury)

- Ulazi: stvarno raspoloživa vlastita sredstva po računu i valuti (knjižni saldo, rezervacije, iskorišćeno i slobodno prekoračenje odvojeno), otvorene stavke, nefakturisane narudžbe, ostatak avansa, ponavljajuće stavke (plate, porezi, najam, krediti, pretplate), ručni događaji plana, tri scenarija s vidljivim pretpostavkama.
- Motor: dnevna projekcija po računu, valuti i banci; redoslijed knjiženja; automatsko pokriće minusa; dostupnost transfera između banaka; uplata na račun u minusu prvo smanjuje dug; realizacija zamjenjuje odgovarajući dio plana; dospjelo neplaćeno ide u prvi dan s oznakom kašnjenja.
- „Koliko smijem danas“ = max(0, min po danima horizonta (projektovano raspoloživo − obavezna rezerva)), zatim ponovna simulacija s konkretnom isplatom po računu. Ako nedostaje bitan ulaz (izvod stariji od dozvoljenog, ERP presjek star, neodobrene vjerovatne obaveze) prikazuje se „Nije moguće potvrditi“ i spisak šta nedostaje.
- Snimci prognoza po sedmici s mjerenjem greške. Simulator narudžbe (faza 2) koristi isti motor: proforma → događaji plana (avans, ostatak, transport, carina, uvozni PDV, povrat PDV-a) → tabela bez/sa narudžbom.

## 9. Model podataka (grupe tabela)

- Organizacija i pristup: organizations, users, roles, permissions, user_scopes (sektor, brend, kupci), sessions, audit_log, exports_log.
- Partneri: partners, partner_tax_ids, partner_bank_accounts (verzije, status provjere), partner_aliases.
- Dokumenti: files (ključ, sha256, tip, veličina, izvor, karantin), documents, document_pages, document_versions, document_links (veza na entitet), mail_messages, mail_attachments.
- OCR: ocr_jobs, ocr_results (alat, verzija, stranica), extracted_fields (polje, vrijednost, pozicija, pouzdanost, izvor), line_item_mappings.
- Obaveze i naplata: invoices, invoice_lines, invoice_status_history, advances, allocations (faktura↔plaćanje↔avans, više-prema-više), credit_notes, open_items, purchase_orders, goods_receipts.
- Banke: banks, bank_accounts, credit_facilities, statements, statement_lines, transactions, transfer_links, fx_conversions, fx_rates (datum, izvor), card_reservations, *_staging tabele.
- Plan: plan_events, scenarios, scenario_assumptions, forecast_snapshots, forecast_errors, reserve_settings, decision_queue.
- ERP: erp_sources, erp_packages, erp_records, erp_mappings, erp_discrepancies, period_locks.
- Sistem: jobs, failed_jobs, job_runs (idempotentnost, pokušaji, trajne greške), integration_health, settings (verzionisane).

Ključna ograničenja: jedinstveno (organization_id, sha256) na files; jedinstveno (supplier_id, normalized_number, fiscal_year, type) na invoices uz izuzetak za stornirane; jedinstveno (bank_account_id, fiscal_year, statement_number) na statements; jedinstveno (erp_source_id, entity, source_id, source_version) na erp_records; svaki iznos ima valutu, a istorijske stavke svoj kurs i izvor.

## 10. Red poslova, cron i privatni radnik

- Cron: `* * * * * php artisan schedule:run`. Raspored: `queue:work --max-time=55 --stop-when-empty` svake minute uz `withoutOverlapping`; `mail:poll` svakih 10 min; `erp:pull` svakih 15 min kad postoji API; `statements:expect-check` i `forecast:snapshot` dnevno; `backup:run` noću.
- `job_runs` čuva vrstu, hash ulaza, pokušaje, stanje i grešku; isti ulaz se ne obrađuje dvaput; trajne greške idu na Kontrole.
- Radnik: PHP ili Python servis na VPS-u ili računaru u firmi (tu Docker smije). Preuzima poslove `GET /api/v1/worker/jobs` uz token i zakup (lease), skida fajl preko jednokratne potpisane rute, pokreće tesseract/pdftoppm, vraća rezultat `POST /api/v1/worker/jobs/{id}/result`. Radnik nema pristup bazi ni drugim dokumentima.

## 11. Sigurnost, okruženja i deploy

- Okruženja: lokalno (Docker/Herd), demo (finance-claude.wingsmedia.ba, demo baza, sintetički podaci), staging, produkcija. Produkcija na posebnom VPS-u ako cPanel ne daje izolaciju od webshopa (codex 2).
- Demo zaštita: prijava + MFA, uz to Cloudflare Access ili IP lista i `noindex`. Demo nikad ne dobija stvarne tokene mejla ni ERP-a.
- Deploy: GitHub Actions pravi paket; na server ide preko SSH u `releases/<verzija>`, `current` simlink, document root `current/public`; migracije uz prethodni backup; rollback je vraćanje simlinka i baze. Health ruta provjerava bazu, zaostatak reda, datum posljednjeg izvoda i posljednjeg ERP paketa. Detalji u docs/CPANEL.md.
- Tajne u `.env` van repozitorija, odvojene po okruženju; tokeni mejla i konektora šifrovani u bazi.
- Logovi bez OCR teksta, plata, tajni i punih brojeva računa. Izvoz osjetljivih podataka u `exports_log`.
- Backup: noćni dump baze i fajlova, šifrovan, van servera (S3-kompatibilno skladište, npr. Cloudflare R2); mjesečni test vraćanja na čistu bazu (codex test 8).

## 12. Matrica automatizacije (što manje ručnog rada)

| Korak | Automatski | Čovjek | Napomena |
|---|---|---|---|
| Prijem izvoda iz mejla | da | ne | izuzeci na Kontrole |
| Parsiranje i knjiženje izvoda | da, ako kontrole prođu | samo pale kontrole | nikad lažne korekcije |
| Vlastiti transferi, konverzije, naknade | da | ne | pravila po računu |
| Uparivanje uplata i faktura | da uz referencu + partner + iznos | nejasni prijedlozi | prag podesiv |
| Prijem faktura iz mejla i fotografija | da | ne | |
| OCR i prijedlog polja | da | Ena potvrđuje | cilj: jedan klik za poznatog dobavljača |
| Duplikati | da, blokira | pregled mogućih | foto + PDF iste fakture |
| Odobrenje obaveze | ne | Miloš | opcija: auto-odobrenje ponavljajućih ispod praga, podrazumijevano isključeno |
| Plaćanje | nikad | izvoz liste za banku | aplikacija ne izvršava naloge |
| ERP sinhronizacija | da | razlike na Kontrolama | |
| Zatvaranje mjeseca | ne | knjigovođa | zatvoren mjesec se ne mijenja tiho |

## 13. Prvi razvojni ciklus

1. Skelet Laravel aplikacije, uloge i prava, MFA, audit, demo seed sa sintetičkim podacima.
2. Documents inbox: upload (telefon i desktop), karantin, originali, PDF tekst, OCR adapter s lokalnim testom na slici, duplikati, tipizacija.
3. Partneri, fakture, avansi, raspodjele, statusi, četiri oka, testovi 1, 2 i 7 iz codexa.
4. Banke: uvoz iz fajla za NLB i ASA na primjerima, staging i kontrole, limiti i krediti, transferi i konverzije, testovi 3, 4 i 5.
5. Plan 13 sedmica, „koliko smijem danas“, „Danas za odluku“, test 6; ekran Danas i Kontrole.
6. Mail ingest adapter (Graph/Gmail) iza prekidača, ERP uvoz iz fajla i format paketa, OpenAPI za /api/v1.
7. Demo deploy na finance-claude.wingsmedia.ba, STATUS.md, uputstvo, rezultati testova.

Zatim: mejl uživo na odobrenom sandučetu, PANTHEON konektor ili API, privatni OCR radnik, faza 2.

## 14. Otvorena pitanja

Uz svako pitanje je pretpostavka s kojom krećem ako odgovor izostane.

### A. PANTHEON

1. Koja verzija i edicija PANTHEON-a, i da li licenca uključuje Datalab API/web servise? Pretpostavka: nema API licence; krećem s uvozom iz fajla i formatom paketa, pa dodajem konektor nad SQL pogledima ili API kad dobijem pristup.
2. Gdje PANTHEON radi: server u firmi u Brčkom, kod partnera, ili Datalab hosting? Ima li javnu adresu ili VPN? Pretpostavka: lokalni Windows server bez javne adrese, dakle konektor u lokalnoj mreži.
3. Ko može napraviti SQL korisnika samo za čitanje i poglede (Tarik, Ilija, Datalab partner)? Mogu li odmah dobiti anonimizovane izvoze partnera, faktura, otvorenih stavki i kursne liste za mapiranje?
4. Koji moduli PANTHEON-a su u upotrebi (robno, POS, plate, osnovna sredstva)? Jedno pravno lice ili više, koliko poslovnica i magacina?

### B. Mejl i izvodi

5. Mejl platforma za wingsmedia.ba: Microsoft 365 ili Google Workspace? Pretpostavka: Microsoft 365.
6. Mogu li se otvoriti sandučići `izvodi@` i `fakture@` i preusmjeriti pošta banaka tamo, ili aplikacija čita folder u tvom sandučetu? Pretpostavka: posebni sandučići, aplikacija ne vidi ostalu poštu.
7. U kom formatu NLB i ASA šalju izvode (PDF, XLSX, CSV, XML), kojom dinamikom i da li su zaštićeni lozinkom? Trebam 2–3 primjera po banci i formatu, mogu biti zamagljeni. Bez primjera parseri su pogađanje i to ću jasno označiti.
8. Spisak računa i valuta (NLB BAM/EUR/USD, ASA …) i kreditnih linija (prekoračenje, revolving, dugoročni kredit za halu) s limitima. Stvarni brojevi računa za demo ne trebaju.
9. Dolaze li fakture dobavljača mejlom i želiš li i njih automatski? Pretpostavka: da.

### C. Hosting i demo

10. finance-claude.wingsmedia.ba: cPanel nalog (provajder, PHP verzija, SSH, Composer, cron, tesseract/poppler) ili VPS? Dobijam li SSH pristup ili ti postavljaš paket? Pretpostavka: dobijam SSH na poseban nalog ili VPS za demo; bez toga isporučujem paket i uputstvo.
11. Ide li domen preko Cloudflarea i želiš li demo zaštititi Cloudflare Accessom ili IP listom pored prijave? Pretpostavka: Cloudflare DNS, Access ako je dostupan.
12. Gdje da radi privatni OCR radnik: VPS, računar u firmi, ili isti server ako ima tesseract? Pretpostavka: isti server ako ima tesseract, inače mali VPS.

### D. Razvoj

13. Repozitorij: GitHub nalog ili organizacija, ime (prijedlog `wings-finance-claude`), privatan. Lokalni folder na ovom računaru za rad (prijedlog `D:\Projekti\wings-finance-claude`). Verzija iz ChatGPT-a ostaje potpuno odvojena.
14. Ostaje li stack iz codexa (PHP + Laravel + Blade/Alpine + MySQL) ili želiš isti stack kao ChatGPT verzija radi poređenja? Pretpostavka: Laravel po codexu.

### E. AI, OCR i privatnost

15. Smijem li u demo fazi, na sintetičkim dokumentima, koristiti Claude API za ekstrakciju polja iz faktura? Lokalni tesseract ostaje osnovni put. Pretpostavka: da za demo, iza adaptera i isključeno podrazumijevano; za produkciju posebna odluka.

### F. Poslovna pravila i korisnici

16. Obavezna rezerva (iznos), cilj vlasničke isplate (5.000 KM mjesečno?), prag iznad kojeg obaveza traži tvoje odobrenje ili sve obaveze, auto-odobrenje ponavljajućih (najam, pretplate)? Pretpostavka: sve obaveze traže odobrenje, rezerva podesiva s početnih 10.000 KM, bez auto-odobrenja.
17. Korisnici demo instance i uloge: Miloš, Ena, Marko, knjigovođa (ime), Tarik i Ilija kao tehnički administratori? MFA preko TOTP aplikacije? Pretpostavka: te uloge sa sintetičkim imenima, TOTP.
18. Gdje je arhiva izvoda (633) i starih faktura: mejl, disk, Drive? Ulazi li anonimizovana istorija u demo ili samo sintetika? Pretpostavka: demo samo sintetika; istorija poslije pilota (codex 8).
