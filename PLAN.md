# PLAN

Statusi: ⬜ nije počelo · 🟨 u toku · ✅ gotovo · ⛔ blokirano (razlog)

## Faza 0 – temelj
- ✅ Specifikacija i arhitektura (`docs/`)
- ✅ Laravel 13 skelet, SQLite lokalno, git
- ✅ GitHub repozitorij `finance-claude.wingsmedia.ba` i veza s Claude projektom
- ✅ Uloge, prava, MFA (TOTP), bez registracije, audit log
- ✅ Demo seed sa sintetičkim podacima (org, korisnici, računi, 91 izvod, dokumenti, fakture, plan)
- ✅ Navigacija: Danas | Fakture | Banke | Obaveze i naplata | Plan 13 sedmica | Kontrole | Postavke
- ✅ UI usklađen sa wingsmedia.ba (logo, boje, zaobljena dugmad; font Klarna Greek čeka odobrenje za kopiranje fajlova)

## Faza 1 – svakodnevna upotreba (Ena i Miloš)
- ✅ Inbox dokumenata: upload (telefon/desktop), karantin, original + SHA-256, stranice, tipizacija, duplikati, potvrda zaglavlja
- ✅ PDF tekst + OCR adapter (Tesseract na radniku, Null) + red poslova; Claude ekstraktor iza prekidača `DOCUMENTS_AI_EXTRACTOR`
- ✅ Partneri i verzije računa dobavljača: unos kao nepotvrđen, potvrda druge osobe uz zabilježen način provjere, povlačenje prethodnog (ekran Obaveze → Računi partnera)
- ✅ Fakture, predračuni, avansi, raspodjele, statusi, četiri oka, prag odobrenja
- ✅ Banke: računi, limiti, uvoz izvoda iz fajla (UI i komanda); parser NLB PDF potvrđen na stvarnim primjerima; ASA ⛔ (čeka primjere)
- ✅ Kontrole salda, duplikati izvoda, vlastiti transferi, konverzije, kretanje novca
- ✅ Uparivanje plaćanja i faktura: automatski uz referencu + partner + iznos, prijedlozi za ostalo, ručno uparivanje i zanemarivanje uz razlog
- ✅ Plan 13 sedmica, scenariji, „koliko smijem danas“, red odluka, 18 mjeseci, snimci i greška prognoze
- ✅ Ekrani Danas i Kontrole (izuzeci s razlogom i linkom, zatvoreni periodi)
- ⛔ Mail ingest (Microsoft Graph) (čeka registraciju aplikacije u Entra ID, `docs/M365.md`)
- ✅ PANTHEON: format paketa, HMAC prijem, uvoz iz fajla, konektor; 🟨 pogledi `wf.*` isprobani na probnoj bazi; čeka se provjera faktura na pravoj (`connector/provjera-faktura.sql`)
- ✅ Obavezni testovi iz CODEX.md 1–9 imaju imenovane testove (oznaka „Codex test N“ u docblocku); paralelni pilot na zaključenom mjesecu čeka stvarne podatke
- ✅ Demo na https://finance-claude.wingsmedia.ba (16.12.2026): SQLite, cron uključen, sintetički podaci; postupak u `docs/CPANEL.md` §10

- ✅ Izvoz CSV/XLSX filtriranog s ekrana Fakture, Obaveze, Banke (račun), Plan (događaji, 13 sedmica); svaki izvoz u exports_log, osjetljivi traže posebno pravo

## Faza 2 – nabavka, zalihe, naplata, porezi
- ✅ Prijem iz mejla (Microsoft Graph, Mail.Read samo na odobrena sandučad): svaka poruka jednom, prilozi u karantin, izvodi u uvoz s kontrolama, fakture u Enin inbox, ostalo evidentirano; isključeno dok Miloš ne registruje aplikaciju (docs/M365.md)
- ✅ Naplata: ekran Naplata s razredima kašnjenja (nedospjelo, 1–15, 16–30, 31–60, 61–90, >90) po valuti i kupcu, limit i vrsta kupca, obećana uplata po fakturi, istorija kašnjenja, prodaja vidi samo svoje kupce; kontrole za prekršeno obećanje i kupca preko limita
- ✅ Fiksni troškovi: najam, rate, pretplate i ostalo se unose jednom i prave odlive za 18 mjeseci (verzije iznosa, faktura zamjenjuje planirani iznos, vezivanje za izvod)
- ✅ Plate i zbirni doprinosi s bankovnih izvoda (odluka Miloša 16.12.2026; bez veze s Evidencijom prisustva): prepoznavanje po opisu i ručna oznaka, procjena narednih mjeseci po posljednjem završenom. Riječi u opisu treba potvrditi na stvarnom izvodu s isplatom plata
- ✅ Porezi: ekran Porezi s kalendarom (PDV po mjesecu iz faktura: izlazni − ulazni, akontacija iz pravila, godišnji porez), pravila s datumom važenja, potvrda knjigovođe, plaćeno; obaveze ulaze u plan 13 sedmica kao odlivi (povrat kao procijenjeni priliv); kontrole za nepoznat i nepotvrđen iznos
- ✅ PANTHEON: mapiranje ulaznih i izlaznih faktura i otvorenih stavki iz `wf.*` pogleda (nova faktura ulazi, postojeća se povezuje, razlika ostaje na Kontrolama); kolone pogleda su ugovor u docs/PANTHEON.md §3
- ✅ Nabavka: ekran Nabavka sa simulatorom proforme (roba, popust, kurs, avans i ostatak, prevoz, carina, špedicija, uvozni PDV s povratom, kursni rizik, kamata, MOQ i pakovanje, sezona, budžet) i četiri varijante s najnižim saldom, datumom, potrebnim kreditom i količinom koja staje u budžet; sačuvane simulacije; narudžba iz varijante; nefakturisane narudžbe u planu kao vjerovatan odliv po rasporedu novca; vezivanje faktura i prijema umanjuje plan
- ✅ Zalihe: uvoz iz fajla (CSV/XLSX, Komoran/Sync/webshop) idempotentan po hashu fajla i reda; spoljne šifre se mapiraju na artikal uz potvrdu (prijedlog po SKU/EAN, nikad tiho); serije po prijemu s preostalom količinom (FIFO procjena označena, transfer ne podmlađuje); stanje po lokaciji, starost 0–30…>730 po brendu, vrijednost po nabavnoj, mrtva zaliha, nestašice s procjenom izgubljene prodaje, dana pokrivenosti; profil „stanje na dan“ knjiži razliku kao usklađenje; kontrole
- ❌ Ne radi se: Kuriri (X Express). Odluka Miloša 16.12.2026: pošiljke i otkup već vodi Komoran. Modul je isključen (`COURIER_ENABLED=false`), kod i podaci ostaju; izvoz ni API X Expressa više nisu potrebni
- ✅ Rezervisano, raspoloživo, u dolasku i avansirano po artiklu: stavke narudžbi dobavljaču (ručno ili iz fajla, šifra dobavljača se mapira uz potvrdu), prijem po stavkama, narudžbe kupaca iz fajla kao rezervacije, plaćeni avans raspoređen na robu koja nije stigla; nepoznato se prikazuje kao nepoznato; kontrole. Kolone i statusi se usklađuju kad stignu stvarni izvozi iz Komorana i webshopova
## Faza 3 – profitabilnost
## Faza 4 – Brain, AI, MCP

## Potvrđeno
- Obavezna rezerva: 60.000 KM (podesivo u Postavkama, verzionisano).
- Cilj dobiti 5.000 KM mjesečno je cilj, ne obaveza ni pravo na isplatu.
- Claude API smije se koristiti za ekstrakciju polja (iza prekidača, ključ u `.env`).
- Mejl: Microsoft 365; sandučad `izvodi@` i `fakture@` ili folder u Miloševom sandučetu.
- Demo koristi samo sintetičke podatke.
