# STATUS

## 16.12.2026 – ciklus 0
- Napravljen Laravel 13 skelet (PHP 8.3), SQLite lokalno, migracije prolaze, git inicijalizovan.
- Specifikacija (`docs/CODEX.md`) i arhitektura (`docs/ARHITEKTURA.md`) u repozitoriju.
- Pregledani primjeri: dva NLB PDF izvoda (USD račun, jedna stranica, tekstualni sloj postoji, generisao Oracle AS-PDF) i jedan CSV izvoz transakcija. Nedostaju: NLB BAM i EUR izvodi s više stavki i stranica, ASA izvodi.
- Testovi: samo podrazumijevani Laravel testovi.
- Sljedeći korak: GitHub repozitorij + veza s Claude projektom, zatim uloge/prava i inbox dokumenata.

## 16.12.2026 – ciklus 1
- Faza 0 gotova: šema baze, 42 modela, uloge i prava (Ena ne odobrava, marketing ne vidi plate), MFA, audit, Postavke s verzionisanim pravilima (rezerva 60.000 KM).
- PANTHEON prijem potpisanih paketa (HMAC, idempotentno), konektor za Windows, uvoz iz CSV/JSON. Pogledi `wf.*` čekaju rezultate upita.
- Moduli faze 1 u domenu i UI: Dokumenti (prijem, karantin, PDF tekst, OCR red, polja, duplikati, potvrda), Obaveze (statusi, četiri oka, avansi, raspodjele, izloženost), Banke (NLB PDF parser potvrđen na stvarnim izvodima, CSV, kontrole, prenosi, konverzije, dug, kretanje novca), Plan (saldo po računu, plan događaja, projekcija 91 dan, „koliko smijem danas“, red odluka, 13 sedmica, 18 mjeseci, snimci).
- UI u stilu wingsmedia.ba. Ekrani: Danas, Fakture, Banke, Obaveze i naplata, Plan, Postavke. Kontrole još nema.
- Raspored: OCR svakih 5 min, snimak plana 06:30, red poslova svakih 5 min (`schedule:run` iz crona).
- Testovi: 138 (137 prolazi, 1 preskočen: stvarni tesseract nije instaliran). Obavezni scenariji 1–8 imenovani.
- Demo baza: `migrate:fresh --seed` s `DEMO_PASSWORD`; 91 izvod, 26 faktura, 3 dokumenta, 34 događaja plana. Demo pokazuje granicu 0,00 KM jer planirani odlivi premašuju prilive uz rezervu 60.000 KM; objašnjenje je na ekranu.
- Čeka Miloša: `/send-to-project`, dozvola za kopiranje fonta, rezultati PANTHEON upita, registracija u Entra ID, primjeri NLB BAM/EUR i ASA izvoda, cPanel podaci.

## 16.12.2026 – ciklus 2
- Uparivanje plaćanja i faktura (`app/Domain/Reconciliation`): partner po IBAN-u ili nazivu, broj fakture iz opisa (prozori segmenata, normalizacija kao kod duplikata), iznos u podesivoj toleranciji. Automatski samo referenca + partner + valuta + iznos i jedinstven kandidat; sve drugo prijedlog. Dvije jednake uplate ostaju dvije. Ekran Banke → Uparivanje, komanda `reconciliation:run` svaki dan u 06:10.
- Ekran Kontrole (`app/Domain/Controls`): izvodi na provjeri i koji kasne, nedostajući kurs, prijedlozi i neuparene transakcije, mogući duplikati dokumenata, zbir koji se ne slaže, obaveze bez roka, dospjele, odobrenja koja čekaju, nepotvrđeni računi dobavljača, OCR greške, pali poslovi, ERP razlike, zdravlje integracija, odstupanje prognoze, zatvoreni periodi.
- Testovi: 148 (147 prolazi, 1 preskočen).

## 16.12.2026 – ciklus 3
- Izvoz CSV (`;`, BOM, decimalni zarez) i XLSX (openspout) s ekrana Fakture, Obaveze/Potraživanja, Banke → račun, Plan (događaji i 13 sedmica). Isti filter i ista prava kao ekran; bankovne transakcije i plan s platama traže `export.sensitive`. Svaki izvoz u `exports_log`.
- Računi partnera (Obaveze → Računi partnera): unos kao nepotvrđen, potvrda druge osobe uz obavezan opis provjere (telefon, poznati kontakt), odbijanje, povlačenje; promjena računa je označena uz prethodni potvrđeni. Kontrole prijavljuju nepotvrđen račun na otvorenoj obavezi.
- Testovi: 156 (155 prolazi, 1 preskočen).

## 16.12.2026 – ciklus 4
- Prijem iz mejla: `mail:ingest` svakih 10 min (samo kad je `MAIL_INGEST_DRIVER=graph`), Graph klijent s aplikacijskim tokenom, klasifikacija po sandučetu / pošiljaocu banke / ključnim riječima; izvod → `StatementImportService` (idempotentno po hashu), faktura → dokument + cjevovod, ostalo → karantin. Greška na jednom prilogu ne ruši ostale; status u `integration_health` (mail_ingest) i na Kontrolama. Testirano s izvorom iz niza; stvarni Graph čeka ključeve.
- Naplata (`/naplata`): starosna struktura, kupci po kašnjenju s limitom, obećanjem i istorijom, obećanje po fakturi, izvoz. Nova polja: `partners.credit_limit`, `partners.customer_kind`, `invoices.promised_on/promise_note/promised_by`.
- Navigacija: Obaveze i Naplata su odvojene stavke.
- Testovi: 165 (164 prolazi, 1 preskočen).

## 16.12.2026 – ciklus 5
- Porezi (`/porezi`, pravo `tax.view`, potvrda `tax.confirm` za knjigovođu i direktora): tabele `tax_rules` (stopa, fiksna akontacija, dan i mjesec dospijeća, važi od) i `tax_obligations` (procjena + osnova, potvrda, status estimated/confirmed/refund/paid). Podrazumijevano: PDV 17 % do 10. u mjesecu, akontacija do 10. (iznos nepoznat dok ga knjigovođa ne unese), godišnji do 31.3. `tax:sync` 06:20 dnevno i pri otvaranju ekrana. Fakture bez PDV polja ili kursa se broje i prijavljuju, ne pretpostavlja se stopa.
- PANTHEON: `ErpInvoiceMapper` za `invoice_in`, `invoice_out`, `open_item`; zapis bez partnera ili nepotpun čeka kao `pending`. Dokumentovan ugovor kolona za šest `wf.*` pogleda.
- Testovi: 174 (173 prolazi, 1 preskočen).

## 16.12.2026 – ciklus 6
- Nabavka (`/nabavka`, prava `purchasing.view` / `purchasing.edit`): `ProformaSimulator` razdvaja nabavni trošak (roba + prevoz + carina + špedicija) od novca potrebnog za uvoz (+ uvozni PDV koji se vraća kao procijenjeni priliv). Varijante: redovna, smanjena (pola, po pakovanju), odgođena (+30 dana), bez kupovine; za svaku projekcija kroz `ForecastEngine` (nova opcija `extra_events` sa predznakom) daje najniže raspoloživo, datum, prvi dan ispod rezerve, potreban kredit i kamatu. Količina koja staje u budžet poštuje MOQ i pakovanje; upozorenje na prijem poslije sezone.
- Narudžbe: `OrderPlanSync` (poziva se iz `PlanEventSync`) stavlja nefakturisani dio otvorene narudžbe u plan po `cash_schedule` (avans, ostatak) kao vjerovatan odliv; vezana faktura smanjuje, prijem cijele narudžbe realizuje. Tabela `purchase_simulations`; `purchase_orders` dobija `cash_schedule`, `note`, `created_by`.
- Ulaz brojeva: mašinski zapis (tačno 4 decimale) se uzima doslovno, korisnički kroz `Money::parse`; kurs uvijek s decimalnom tačkom ili zarezom.
- Testovi: 179 (178 prolazi, 1 preskočen).

## 16.12.2026 – ciklus 7
- Zalihe (`/zalihe`, prava `inventory.view` / novo `inventory.edit` za nabavku i direktora): tabele `items`, `item_aliases` (spoljna šifra → artikal, status pending/suggested/mapped/ignored, potvrda uz korisnika i vrijeme), `stock_locations`, `stock_imports`, `stock_movements` (jedinstveno po izvoru i hashu reda), `stock_lots` (serije s datumom prijema, preostalom količinom i nabavnom; `estimated` kad je FIFO procjena ili usklađenje bez prijema).
- `InventoryImport`: CSV/XLSX kroz OpenSpout, kolone po sinonimima iz `config/inventory.php` (Komoran, Sync, webshop; dopunjava se na stvarnim primjerima). Isti fajl (hash) je duplikat, isti red ne pravi drugo kretanje. Profil `movements` (prijem, prodaja, povrat, transfer, usklađenje) i `snapshot` (stanje na dan → razlika kao usklađenje). Nemapirana šifra ulazi u red za potvrdu; tačno poklapanje SKU/EAN je samo prijedlog. Kretanja ulaze u stanje tek poslije potvrde.
- `StockLedger`: prijem otvara seriju, izlaz troši najstarije (FIFO procjena kad izvor nema serije), interni transfer prenosi seriju sa starim datumom i nabavnom, manjak ulazi kao negativna procijenjena serija (nepotpuni brojevi se vide, ne skrivaju).
- `StockPosition`: stanje po lokaciji, starost po brendu u razredima 0–30/31–90/91–180/181–365/366–730/>730, vrijednost po nabavnoj (nepoznata cijena = „nepoznato“, ne nula), mrtva zaliha (bez prodaje > 180 d), nestašica (prodaja u 30 d, stanje ≤ 0) s procjenom izgubljene prodaje, dana pokrivenosti po prodaji 90 d. Rezervisano, u dolasku i avansirano nemaju izvor dok narudžbe nemaju stavke: ne prikazuje se nula. Opseg po brendovima iz `Scope`; izvoz CSV/XLSX.
- Kontrole: `inventory_unmapped`, `inventory_dead_stock`, `inventory_negative`.
- Testovi: 183 (182 prolazi, 1 preskočen). Fixture `tests/Fixtures/inventory/komoran_kretanja.csv` je sintetička.
- Čeka: primjer izvoza iz Komorana/Synca i spisak webshopova (da se sinonimi kolona i vrste dokumenata usklade sa stvarnim fajlovima).

## 16.12.2026 – ciklus 8
- Kuriri (`/kuriri`, prava `courier.view` za direktora, administraciju, knjigovođu i veleprodaju; `courier.edit` za direktora i administraciju): tabele `courier_imports`, `courier_shipments` (pošiljka, referenca, primalac, otkup, status, datumi, obračun, naplaćeno, provizija, neslaganje), `courier_settlements` (obračun: naplaćeno, provizija, neto, neto iz dokumenta, potraživanje od kurira, uplata).
- `CourierService`: uvoz pošiljki (portal kurira ili webshop; ponovni uvoz ažurira status i datume, isti fajl je duplikat) i obračuna (broj i datum iz forme, neto iz dokumenta kao provjera). Pošiljka se veže za izlaznu fakturu po broju fakture, broju narudžbe ili kupcu + otvoreni iznos; inače čeka ručno vezivanje ili „bez fakture“. Otkup po obračunu zatvara fakturu kupca kao dokumentovanu gotovinu (dokaz: obračun i pošiljka), najviše do otvorenog iznosa, višak se bilježi kao neslaganje. Neto obračuna postaje izlazna faktura prema partneru X Express (dospijeće + 3 dana); uplata kurira (promet u korist, isti iznos, ime kurira ili broj obračuna u opisu) je zatvara.
- Neslaganja: otkup po pošiljci ≠ po obračunu, vraćena pošiljka s naplatom, neto iz dokumenta ≠ po stavkama, provizija iznad prosjeka × 1,5 (tek kad ima bar 10 obračunatih pošiljki; prije toga prosjek je „nepoznat“, ne nula).
- Plan: `CourierPlanSync` (iz `PlanEventSync`): pošiljka s otkupom bez obračuna je priliv vrste `courier` (isporučena: očekivano, poslata: procjena i vjerovatno) na datum isporuke + 7 + 3 dana; faktura kupca vezana za pošiljku ne ide u plan posebno (ne četiri priliva); po obračunu događaj pošiljke se gasi, a potraživanje od kurira ide redovnom sinhronizacijom.
- Kontrole: `courier_unremitted` (isporučeno prije više od 14 dana bez obračuna), `courier_unpaid`, `courier_discrepancy`, `courier_unmatched`.
- Testovi: 188 (187 prolazi, 1 preskočen). Fixture u `tests/Fixtures/courier/` je sintetička.
- Čeka: stvarni izvoz pošiljki i obračun iz X Expressa (sinonimi kolona i statusi se usklađuju na njima); pristup X Express API-ju ako postoji.

## 16.12.2026 – ciklus 9
- Priprema demoa za cPanel: migracije i cijela suita provjerene na MySQL 8.0 (lokalno); ispravljena migracija `2026_12_16_2A0001` (MySQL ne dozvoljava brisanje indeksa koji nosi strani ključ prije nego što postoji zamjena) i proširen `statements.statement_number` na 60 znakova (CSV izvoz daje 25; SQLite to ne provjerava, MySQL odbija). `docs/CPANEL.md` dopunjen: raspored crona, demo seed, provjere prije deploya i kontrolna lista prvog pokretanja. `robots.txt` zabranjuje indeksiranje.
- `OperationsDemoSeeder` (u `DatabaseSeeder`): demo zaliha (Komoran) i kurira (X Express) iz sintetičkih fajlova u `database/seeders/data`, jer paket za cPanel ne nosi `tests/`.
- Kontrole za codex test 9: `erp_missing` / `erp_stale` (posljednji paket stariji od `treasury.erp_max_lag_days`, prikazuje datum zadnjeg pouzdanog presjeka) i `locked_period_change` (fakture, izvodi i raspodjele unesene poslije zaključavanja s datumom u zaključanom periodu: crveno, ne tiho). Imenovani test `test_codex_9_…`; testovi 3, 4 i 7 dobili oznake u postojećim testovima.
- Testovi: 189 (188 prolazi, 1 preskočen) na SQLite i MySQL 8.
- Čeka Miloša: cPanel (PHP, poddomen, MySQL, način prenosa), PANTHEON upiti, Entra registracija, stvarni primjeri u `samples/private/`, odobrenje za font.

## 16.12.2026 – ciklus 10
- Rezervisano, raspoloživo, u dolasku i avansirano (codex 5), `StockCommitments`. Raspoloživo = fizičko − rezervisano; dolazak i avans se nikad ne dodaju na fizičko stanje. Nove tabele: `purchase_order_lines`, `goods_receipt_lines`, `sales_orders`, `sales_order_lines`.
- Narudžbe kupaca: profil uvoza „orders“ na ekranu Zalihe (obavezni broj narudžbe, šifra, količina; status i otpremljeno po mogućnosti). Noviji fajl zamjenjuje stanje iste narudžbe. Prodaja iz kretanja s istim brojem narudžbe umanjuje rezervaciju, pa se ista roba ne oduzima dvaput. Neprepoznat status ostaje rezervisan i prijavljen. Podaci o kupcu se ne čuvaju. Bez ijednog uvoza rezervisano i raspoloživo su „nepoznato“.
- Nabavka: stavke narudžbe (artikal iz šifarnika, šifra dobavljača ili CSV/XLSX), prijem po stavkama, ispravka količine uz razlog. Status narudžbe sa stavkama prati količine. Narudžba bez stavki radi kao ranije po iznosu, a dolazak za njen brend je „nepoznato“.
- Avansirano = plaćeno na vezane fakture (avans primijenjen na konačnu broji se jednom) − vrijednost prijema, raspoređeno po vrijednosti stavki koje nisu stigle. Bez preračuna valuta. Vidi ga samo ko ima `purchasing.view`, i u izvozu.
- Prijem na ekranu Nabavka umanjuje dolazak; fizičko stanje raste tek uvozom prijema iz Komorana.
- Ispravka: uvoz CSV/XLSX kroz pregledač (Zalihe, Kuriri) nije radio jer privremeni fajl nema ekstenziju; format se sada prepoznaje po sadržaju.
- Kontrole: `inventory_oversold`, `reservation_unknown_status`, `reservation_stale`, `purchase_order_overdue`, `purchase_order_without_lines`.
- `OrdersDemoSeeder` (idempotentan, može sam na postojećem demou). `public/.htaccess` u repozitoriju je usklađen s onim na demou (HTTPS, noindex).
- Testovi: 204 (203 prolazi, 1 preskočen).

## 16.12.2026 – ciklus 11
- Modul Kuriri isključen odlukom Miloša (posao već radi Komoran): nema ga u meniju, adresa vraća 404, kontrole ga ne prijavljuju, a fakture kupaca su u planu kao obična potraživanja umjesto otkupa. Prekidač `config/courier.php` → `enabled` (`COURIER_ENABLED`, podrazumijevano isključen). Kod, tabele i podaci nisu brisani. Demo seeder više ne pravi pošiljke.

## 16.12.2026 – ciklus 12
- PANTHEON: primljeni rezultati 1a–1d. Glavna knjiga i bankovni izvodi u bazi WINGSMEDIA su prazni, pa otvorene stavke ne mogu odatle. Čeka se rezultat `connector/istrazivanje-dokumenti.sql` (2a) i odgovor gdje se vodi knjigovodstvo; tek onda definicije `wf.*` pogleda.
- Konektor: ispravljeno pamćenje zadnje pozicije (ranije se nije snimalo u PowerShellu 5.1), čitanje do kraja u paketima, zapisi s istim vremenom se ne gube, preklapanje 10 minuta, stanje se pomjera samo uz izričitu potvrdu prijema. Provjereno s lokalnom aplikacijom i zamijenjenim SQL čitanjem; sam SQL još nije isproban na stvarnom serveru.
- Prijem: faktura koja stigne prije partnera mapira se kad partner stigne (posljednja verzija zapisa).
- Testovi: 206 (205 prolazi, 1 preskočen).

## 16.12.2026 – ciklus 13
- PANTHEON: pogledi isprobani na WINGSMEDIA_TEST (931 partner); probna baza nema faktura iz 2026, pa se fakture provjeravaju čitanjem prave baze (`connector/provjera-faktura.sql`).
- Povrat i knjižno odobrenje iz ERP-a: pozitivan iznos u aplikaciji, jednom umanjuje fakturu na koju je u ERP-u vezan, bez obzira na redoslijed dolaska. Odobrenje više nije otvoreno potraživanje ni priliv u planu; neraspoređeni dio je na Kontrolama.
- Dvije šifre iste firme (isti JIB) vode na jednog partnera; isti naziv bez JIB-a se ne spaja.
- Testovi: 209 (208 prolazi, 1 preskočen).

## 16.12.2026 – ciklus 14
- Ekran Fiksni troškovi (`/fiksni-troskovi`): unos jednom, odlivi u planu 18 mjeseci, novi iznos od datuma, završetak, plaćeno uz transakciju s izvoda ili ručno, vraćanje u plan. Nepoznat iznos blokira potvrdu „koliko smijem danas“.
- Plate i doprinosi se čitaju s izvoda (nove vrste transakcija `payroll`, `payroll_contrib`); ručna oznaka na ekranu računa; `php artisan banking:reclassify` primjenjuje pravila na ranije izvode.
- Ispravljeno: plate su se mogle vidjeti bez prava u redu odluka i u upozorenjima plana; kašnjenje je bilo manje za jedan dan (ponoć u Sarajevu naspram datuma iz baze).
- Sedmični i mjesečni zbirovi plana i dalje sadrže plate, i za korisnike koji plate ne vide pojedinačno.
- Demo na cPanel-u ažuriran na 1063d5d (16.12.2026 u 23:43); kopija baze i koda prije ažuriranja je na serveru.

## Ciklus 15 (16.12.2026): priprema za prave podatke
- Obrisana faktura u PANTHEON-u: spisak ID-eva svakih sat vremena, oznaka na Kontrolama, storno potvrđuje čovjek (uplata se oslobađa). Ponovo unesena faktura s istim brojem se povezuje, ne duplira. Faktura koja čeka partnera vidi se na Kontrolama.
- Dogovoreni rok po kupcu (Naplata), za fakture na kojima je rok isti dan.
- `connector/wf-produkcija.sql` (pogledi) i `connector/wf-korisnik.sql` (korisnik samo za čitanje), `connector/postavi.ps1` (postavljanje na server). Konektor je isproban sa zamjenskim čitanjem; SQL skripta i instalacija na pravom serveru još nisu pokretani.
- `app:setup` i `banking:add-account` za praznu pravu aplikaciju.
- Čeka: poseban hosting nalog i adresa za pravu aplikaciju.

## Ciklus 16 (17.12.2026): izvodi za 2026 u pravoj aplikaciji
- Čitaju se svi formati izvoda iz 2026: ASA (KM, EUR, USD), NLB Banja Luka (KM, EUR, USD, stari i novi raspored) i NLB Sarajevo. Svih 719 izvoda prolazi kontrole, uključujući slijed brojeva i salda.
- `php artisan banking:import <folder> --create-accounts` otvara račune firme prema najstarijem izvodu i uvozi podfoldere; ponovljen uvoz ništa ne duplira.
- NLB CMS pregledi (račun deponenata) se ne uvoze, jer je isti pazar već na KM izvodu. Za Visa Biznis Elektron nema parsera.
- Dug po okvirnom kreditu NLB računa se od dana kad je vraćen. Kupovina deviza i plaćanje po istoj referenci su jedan trošak.
- Fakture i Obaveze su jedan modul „Dobavljači“ s karticama „Za provjeru“ i „Za plaćanje“.
- Fiksni troškovi: prijedlozi s izvoda (`RecurringSuggestions`), u plan ulaze tek potvrdom, odbijeni se ne nude ponovo.
- Meni je isti kao u aplikaciji evidencije, na telefonu ladica s lijeve strane.
- Testovi: 262 (261 prolazi, 1 preskočen).

## Ciklus 17 (17.12.2026): izvodi iz mejla i pazar radnji
- Izvodi ASA i NLB Banja Luka stižu preusmjeravanjem iz Hotmaila na izvodi@novac.wingsmedia.ba (prosljeđivač bez lozinke, provjera svakih 10 minuta). NLB Sarajevo ne šalje mejlom.
- Banke → „Pazar radnji“ (`/banke/pazar`): kartice po radnji na dan prodaje, položena gotovina, povrati kupcima i provizija, po danu i mjesecu. Sve se čita s NLB izvoda (`ShopTakings`), bez novih tabela; nazivi radnji po terminalu su u `config/retail.php`.
- Odliv u punom iznosu s oznakom terminala (povrat kupcu, kupovina karticom firme) više nije bankarska naknada; postojeće ispravlja `banking:reclassify`.
- Čeka: dnevna gotovina iz kase prije pologa (`connector/istrazivanje-pazar.sql`).
- Testovi: 270 (269 prolazi, 1 preskočen).

## Ciklus 18 (17.12.2026): povezivanje uplata s fakturama i dnevna kopija baze
- Stanje prije: od 1.621 otvorene fakture kupcima (783.000 KM) povezane su bile samo 2 uplate, jer su se prepoznavali samo brojevi napisani tačno kao u PANTHEON-u, a svaka uplata je ponovo normalizovala sve partnere.
- `PaymentMatcher`: spojen broj (`263000001511`), broj uz slova (`RN26-3000-001379`), skraćen broj uz prepoznatog partnera (`RN 1618`, faktura izdata prije uplate), više faktura u jednoj uplati i više spojenih brojeva, oba samo kad je zbir tačno jednak uplati. Automatski i dalje traži broj + partnera + valutu + iznos.
- Partner se prepoznaje i po računu s kojeg je ranije plaćao i po rijetkoj riječi iz naziva uz pun broj fakture. Brojevi iz ranijih godina i doznake veće od cijelog duga partnera (kurir) više ne prave lažne prijedloge.
- Broj predračuna: `connector/wf-predracuni.sql` dodaje `order_reference` u pogled `wf.izlazne_fakture`; uplata „po predračunu“ tada ide na fakturu koja je iz njega nastala. Pokreće administrator baze.
- `reconciliation:run` radi svakog sata od 6 do 23. `db:backup` svaki dan u 05:30 (docs/CPANEL.md, odjeljak 7).
