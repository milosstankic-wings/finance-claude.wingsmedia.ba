# Wings Finance | Razvojni zadatak za Codex

Vlasnik proizvoda: Miloš, Wings Media d.o.o. Brčko. Cilj: finance.wingsmedia.ba. Jezik interfejsa: srpski, ijekavica, latinica. Primarna valuta BAM (KM); EUR i USD; Europe/Sarajevo, dd.mm.gggg, 1.234,56 KM.

## 1. Nalog za prvi razvojni ciklus

Pročitaj cijeli dokument i lokalne upute repozitorija. Pregledaj postojeći kod. Ako je prazan, inicijalizuj aplikaciju. Napravi PLAN.md sa fazama i statusima, zabilježi pretpostavke i odmah implementiraj fazu 1 kao funkcionalnu cjelinu. Ne zaustavljaj se na planu, maketi ili statičkom dashboardu. Za nepoznate integracije napravi adapter, uvoz iz fajla, primjer formata i jasnu poruku šta nedostaje. Ne izmišljaj pristup, podatke ni rezultate. Ne povezuj produkciju, ne šalji dokumente van firme, ne objavljuj aplikaciju i ne iniciraj plaćanja bez izričitog naloga. Radi sa sintetičkim podacima u odvojenoj demo bazi. Na kraju svakog ciklusa pokreni testove, ažuriraj STATUS.md, priloži uputstvo za pokretanje, rezultate i naredni konkretan korak.

Sjeverna zvijezda: rast naplaćene prodaje i doprinosa dobiti uz manje novca vezanog u robi, manje nepotrebnih troškova i dovoljno novca za dospijeća. Nemoj optimizovati jednu metriku nauštrb drugih. Prvo obezbijedi tačne brojeve i pregled obaveza, pa preporuke.

## 2. Arhitektura i smještaj

Napravi jednu modularnu web aplikaciju sa relacionom bazom, privatnim dokumentima i verzionisanim API-jem /api/v1. Poslovna pravila dijele UI, API, uvoz i kasniji MCP. Bez posebnih mikroservisa u prvoj fazi. PANTHEON je izvor za knjiženja, banka za izvršenja, aplikacija za planove, odobrenja i dokumente. Ne zamjenjuj knjigovodstvo.

- Ako nema postojećeg stacka, preferiraj PHP + Laravel + Blade/Alpine + MySQL/MariaDB, uz podržane kompatibilne verzije zaključane u repozitoriju. Frontend izgradi lokalno ili u CI; server ne mora imati Node. Razvoj može koristiti kontejnere, produkcija ne smije zavisiti od Dockera, root prava ili trajnog procesa.
- Prije instalacije napravi provjeru hostinga: zaseban cPanel nalog ili izolovan server, podesiv document root na public/, PHP CLI i web verzija, ekstenzije, Composer ili gotov paket sa vendor/, baza, cron, dozvoljene komande, izlazni HTTPS, memorija, vrijeme izvršavanja, limiti fajlova, prostor, TLS, kopije i vraćanje. Subdomen sam ne izoluje finansije od kompromitovanog webshopa. Ako nema izolacije, produkciju smjesti na poseban VPS uz isti subdomen.
- Red poslova u bazi, cron pokreće ograničene serije, zaključavanje protiv preklapanja, ponovni pokušaji s pauzama, evidencija trajnih grešaka i idempotentnost. Nedostupan OCR ne blokira prijem. Ako hosting nema OCR/PDF alate, koristi odvojeni privatni radnik koji preuzima samo odobrene poslove preko HTTPS-a. Ručni unos uvijek radi.
- Aplikacija i privatno skladište van public_html; javni samo public/ i statički resursi. Tajne van repozitorija, odvojeni staging, produkcija bez debug režima. Daj tačne korake za deploy, cron, migracije, backup prije promjene, rollback i provjeru rada u docs/CPANEL.md. Bez javne instalacione skripte.

## 3. Ko šta smije

Prava na serveru po radnji, organizaciji, dokumentu, sektoru i polju. Podrazumijevano zabrani pristup. Ista pravila za pretragu, izvoz, priloge, AI i MCP.

| Uloga | Ovlašćenja |
|---|---|
| Miloš / direktor | Sve finansije, odobravanje, limiti, scenariji, banke, vlasnički tokovi, prava |
| Ena / administracija | Skeniranje, unos, provjera, povezivanje faktura i prijema, priprema plaćanja; bez odobrenja vlastitog unosa, plata i privatnih transakcija |
| Knjigovođa | Usaglašavanje, konta, poreska provjera, mjesečno zaključavanje i izvoz u odobrenom obimu |
| Marko / veleprodaja | Dodijeljeni kupci, potraživanja, rokovi, obećanja plaćanja |
| Nabavka i skladište | Narudžbe, prijemi, količine, odstupanja i odobrene cijene |
| Marketing | Doprinos, prodaja, zalihe i budžet po odobrenim brendovima; bez bankovnih izvoda |
| Tehnički administrator | Konfiguracija i stanje integracija bez automatskog uvida u finansijske dokumente |

MFA, bez javne registracije, sigurne sesije, ograničenje pokušaja, CSRF zaštita, audit pristupa i promjena sa starim i novim vrijednostima, razlogom i korisnikom. Šifrovane kopije van servera, test restauracije, dokumentovani rokovi čuvanja po vrsti dokumenta uz potvrdu knjigovođe. Ne stavljati OCR tekst, plate, tajne ni pune brojeve računa u tehničke logove. Izvoz osjetljivih podataka posebno evidentirati.

## 4. Faza 1 – prva verzija koju Ena i Miloš koriste svaki dan

### 4.1. Enin inbox i OCR

Na telefonu veliko dugme „Slikaj fakturu“, na računaru prevlačenje više fajlova. PDF, JPEG, PNG, HEIC uz dostupnu konverziju ili jasnu alternativu. Omogući dodavanje, okretanje, slaganje i grupisanje stranica, razdvajanje više faktura iz jednog PDF-a, ponovni snimak i pregled prije predaje. Upozori na mutnoću, odsječene rubove i odsjaj. Nakon uspjeha vrati potvrdu i broj dokumenta. Bez trajnog keširanja osjetljivog sadržaja na telefonu.

1. Provjeri stvarni tip, veličinu, broj stranica i dimenzije. Karantin i provjera štetnog sadržaja prije obrade; izoluj parsere. Sačuvaj neizmijenjen original pod nasumičnim ključem, SHA-256 i izvor. Izvedene slike i OCR čuvaj odvojeno. Pristup samo autorizovanom rutom.
2. Izvuci postojeći tekst PDF-a, OCR samo za stranice kojima treba. Implementiraj barem jedan stvarni lokalni OCR adapter i test sa slikom, ne samo simulaciju. Podrži latinicu, ćirilicu, engleski i dokumente stranih dobavljača. Evidentiraj verziju alata, stranicu, poziciju i pouzdanost ako je dostupna. Nepoznato ostaje prazno, nikad izmišljena nula.
3. Prepoznaj tip: faktura, predračun, avansna ili konačna faktura, knjižno odobrenje, otpremnica, prijemnica, carinska deklaracija, transport, ugovor, izvod, ostalo. Smjer ulazni/izlazni. Provjeri ko je izdavalac, a ko primalac; Wings Media ne smije postati sopstveni dobavljač.
4. Predloži dobavljača, JIB/PDV ID, broj i datum, datum isporuke i dospijeća, uslove, valutu, osnovice i poreze po stopi, popuste, dostavu, ukupno, već plaćeno, ostatak, IBAN/račun, poziv, narudžbu, projekat i brend. Za stavke: šifra dobavljača, EAN/SKU, naziv, jedinica, količina, cijena, rabat, porez, iznos. Nepovezane artikle stavi u red za mapiranje. Omogući potvrdu zaglavlja dok stavke čekaju obradu, uz zabranu korišćenja nepotpunih stavki za profitabilnost.
5. Prikaži original i polja jedno uz drugo; na telefonu dodir polja otvara izrez. Označi nesigurne podatke, razlike u zbiru i datume. Obradi oba decimalna formata. Zbir stavki, popusti, porezi i ukupno moraju se slagati prema pravilima zaokruživanja valute. Razlika traži objašnjenje. Promjena računa dobavljača blokira odobrenje do nezavisne provjere.
6. Isti hash ne pravi novu obavezu. Provjeri i kombinaciju dobavljač + normalizovan broj + poslovna godina + tip, zatim sličnost iznosa, datuma, valute i narudžbe. Fotografija i PDF iste fakture idu na pregled kao mogući duplikat. Nikad automatski spajati različite dokumente samo po iznosu.
7. Ena potvrđuje polja, Miloš odobrava obavezu. Neodobrene vjerovatne obaveze prikazati kao rizik u konzervativnom planu. Odvojena stanja: obrada dokumenta, odobrenje, knjiženje, isporuka i naplata. Plaćeno samo na osnovu povezanog izvršenja ili dokumentovane gotovine. Ne mijenjaj original, korekcije verzionisati.

Primjer: predračun 10.000 EUR, plaćen avans 3.000 EUR, zatim konačna faktura 10.000 EUR. Prikaži 3.000 plaćeno i 7.000 otvoreno, nikada 17.000 ili 20.000. Upari narudžbu, prijem i fakturu. Prikaži i plaćenu robu koja nije stigla. Podrži djelimične isporuke, više faktura po narudžbi i jednu fakturu za više brendova.

### 4.2. Banke i usaglašavanje

- NLB i ASA, BAM/EUR/USD, proširivo za Atos. Prvo ručni masovni uvoz CSV/XLSX i PDF-a, kasnije Outlook/Gmail samo za čitanje iz odobrenih sandučića. Evidentiraj izvor, vrijeme, račun, valutu, godinu i broj izvoda, datum knjiženja i valute, referencu, partnera, opis, debit/kredit i saldo. Arhivski cilj za test je 633 jedinstvena izvoda do ranijeg presjeka, ne ugrađuj taj broj u logiku i ne tvrdi da su fajlovi u projektu.
- Posebni parseri po banci i verziji. Obradi ponavljanje zaglavlja i zbirnih redova, prelom stranice, negativna storna i drugačije separatore. Uvoz prvo u privremene tabele sa pregledom i kontrolama. Duplikat ne mijenja stanje, različit sadržaj istog broja traži provjeru. Dvije legitimne jednake uplate ostaju dvije.
- Po računu i valuti: početno + potražuje − duguje = završno. Zbir pojedinačnih stavki mora odgovarati izvodu; provjeri redne brojeve, prethodni saldo i posljednji datum po računu. Greške izdvoji, ne popravljaj ih lažnim transakcijama.
- Upari vlastite transfere na obje strane. Konverziju BAM→EUR i plaćanje iz EUR evidentiraj jednom kao eksterni odliv, naknade odvojeno. Kursna revalorizacija bez prometa nije cashflow. Sačuvaj originalnu valutu, kurs, datum i izvor, KM protivvrijednost, trošak konverzije. Ne koristi današnji kurs za istoriju.
- Kreditni limit nije novac. Razlikuj knjižni saldo, vlastita raspoloživa sredstva, rezervacije, iskorišćeno i slobodno prekoračenje, revolving i dugoročni kredit. Ako banka iskazuje saldo nula i posebno povlačenje, dug računaj jednom. Razdvoji povlačenje, otplatu glavnice, kamatu i naknadu. Nepoznat odnos glavnice i kamate označi za provjeru.
- Povezivanje plaćanja i faktura više-prema-više, uključujući avanse, kartice, kompenzacije, storna i preplate. Prijedlog na osnovu reference, partnera, valute, datuma i iznosa; nejasno traži potvrdu. Odobrenje umanjuje obavezu, ali ne stvara bankovni priliv bez povrata. Ne uvećavaj odliv kad faktura kasnije stigne iz PANTHEON-a.

### 4.3. Početni ekran i plan plaćanja

Na vrhu: datum posljednjeg izvoda svake banke, status usaglašavanja i nedostajući podaci. Tri glavna odgovora: koliko mogu potrošiti danas bez novog duga, kojeg dana je najniži saldo i šta moram riješiti danas. Klik vodi na tačne stavke i izvore.

- Prikaži prilive, odlive, neto tok za mjesec i godinu, bankarsko zaduženje, dospjela potraživanja i obaveze, avanse bez prijema i rezervu. Nedostupno nije nula. Ne prikazuj profit iz razlike bankovnih uplata i isplata.
- Razdvoji poslovanje, investicije (posebno hala), finansiranje, vlasničke tokove i nerazvrstano. Prikaži i Milošev upravljački pogled: stvarni eksterni prilivi minus odlivi, uključujući prenose vlasniku, bez bankarske glavnice i internih prenosa, uz zaseban prikaz pozajmica. Oznaka „isplata dobiti“ nije dokaz privatne potrošnje. Prikaži most od početnog do završnog novca sa svim korekcijama.
- Kalendar po danima 13 sedmica, sedmični zbir i kasnije mjesečni pregled 18 mjeseci. Izvori: otvorene stavke, još nefakturisane narudžbe, ostatak avansa, plate, saradnici, porezi, transport, carina, uvozni PDV, krediti, najam, marketing, povrati i investicije. Svaki plan ima izvor, iznos, očekivani datum izvršenja, dospijeće, status, odgovornu osobu i scenarij. Realizacija zamjenjuje odgovarajući dio plana. Dospjelo neplaćeno prenesi u prvi dan i označi kašnjenje.
- Razlikuj ostvareno, potvrđeno, očekivano i procijenjeno. Tri scenarija sa vidljivim pretpostavkama. Kupac, poslata pošiljka, obračun kurira i njegova uplata nisu četiri priliva. Plan prodaje stare robe ne dodavati ako je već u projekciji ukupne prodaje. Snimaj verzije prognoza i mjeri grešku po sedmici.
- Za svaki dan izračunaj saldo bez novih kreditnih povlačenja. Počni od stvarno raspoloživog vlastitog novca po računu. Modeliraj redoslijed knjiženja, automatsko pokriće minusa i dostupnost transfera po banci i valuti. Uplate na račun u minusu prvo smanjuju dug. Rezervaciju kartice ne oduzimaj dvaput.
- Gornja granica jednokratne isplate danas = maksimum od nule i minimuma dnevnih razlika između projektovanog raspoloživog novca i obavezne rezerve kroz konzervativni horizont, uključujući danas. Ponovi simulaciju sa konkretnom isplatom, provjeri svaki račun, valutiranje i da dug ne raste. Ako već postoji manjak, prikaži iznos i prvi datum. Ako nedostaje bitan ulaz, prikaži „Nije moguće potvrditi“ i šta nedostaje, ne zeleno odobrenje. Budžet buduće narudžbe računaj po njenim ratama, ne pomoću današnjeg salda.
- Lista „Danas za odluku“: partner, rok, posljedica odgode, preostalo, predloženo plaćanje, saldo poslije i razlog. Ručno odobrenje samo mijenja plan, ne izvršava nalog. Moguć izvoz liste za banku bez automatskog slanja. Vlasnička isplata 5.000 KM je podesivi cilj, nikad automatski dug ili pravo na isplatu.

### 4.4. PANTHEON od početka

Prvo uvoz iz knjigovodstvenog izvoza; zatim jednosmjerna sinhronizacija samo za čitanje. Ne pretpostavljaj nazive tabela ni vrstu baze. Ne otvaraj bazu prema internetu. Ako je u lokalnoj mreži, mali lokalni konektor čita odobrene poglede i šalje potpisane inkrementalne pakete preko HTTPS-a. Minimalna prava, stabilni izvorni ID, verzija, vrijeme izmjene, kontrolni zbir, ponovljiv uvoz, storna i naknadne izmjene. Ako nema pouzdane oznake promjene, periodično poredi kontrolne zbirove. Ne piši u ERP.

Napravi docs/PANTHEON.md za Tarika i Iliju: zatraži anonimizovane primjere i mapu partnera, konta, analitičkih kartica, otvorenih stavki, ulaznih i izlaznih faktura i stavki, prijema, magacina, nabavne vrijednosti prodate robe, poreza, avansa, kredita, plata u zbiru, investicija i zaključanih perioda. Provjeri način knjiženja POS-a, pouzeća, rabata, carine, povrata i početnih salda. Navedi šta se dobija odmah, šta po knjiženju i ko rješava razliku. Poredi mjesečne zbirove s bruto bilansom. Sačuvaj nezavisni interni model za budući ERP.

## 5. Faza 2 – nabavka, zalihe, naplata i porezi

- Uvezi Komoran/Sync i webshopove. Mapiraj SKU, EAN, varijantu, boju, veličinu, lokaciju, kolekciju, sezonu, brend i kanal. Dobavljač nije brend: BTS Brčko i Healthcare Srbija su odvojeni partneri, ABA plus može isporučivati Coqui, Take OFF više brendova. Mapiranje uz potvrdu.
- Prikaži fizičko, rezervisano, raspoloživo, u dolasku i avansirano bez dupliranja. Starost po prijemu i preostaloj količini, ne samo posljednjoj nabavci. Interni transfer ne podmlađuje robu. Ako nema serija, označi procjenu po FIFO. Grupe 0–30, 31–90, 91–180, 181–365, 366–730, preko 730 dana. Posebno mrtva zaliha, dani bez prodaje, nestašice, nepotpuni brojevi i izgubljena prodaja uz označenu procjenu.
- Simulator proforme PDF/XLSX: količina, cijena, popust, kurs, avans, ostatak, rok proizvodnje, datum prijema, prevoz, carina, špedicija, privremeni uvozni PDV, kursni rizik, kamate, očekivani povrati, rasprodaja i kanibalizacija postojeće robe. Povratni PDV je potreba za novcem, ne trajni trošak. Odvoji nabavni trošak od novca potrebnog za uvoz. Prikaži redovnu, smanjenu i odgođenu narudžbu i varijantu bez kupovine; izračunaj najniži saldo i datum, potreban kredit, povrat novca i količinu koja staje u budžet uz MOQ i pakovanja. Upozori na isporuku nakon sezone.
- Kupci: nedospjelo, kašnjenje 1–15, 16–30, 31–60, 61–90, preko 90 dana. Limit, odgovorna osoba, obećana uplata i istorija kašnjenja. Posebno tenderi, javne ustanove i garancije. X Express: upari broj pošiljke, naplaćeni iznos, dostavu kupcu, povrat, proviziju, obračun i bankovnu uplatu. Prikaži isporučeno, a nedoznačeno.
- Poreski kalendar s procjenom i potvrdom knjigovođe. Posebno PDV, uvozni PDV, akontacije i godišnji obračun poreza na dobit. Stope i rokovi se verzionišu po datumu, bez pretpostavke da je svaka faktura oporeziva jednako. Podsticaj ili refundacija: očekivano, odobreno, naplaćeno. Hala ima zaseban budžet, kredit i plan dospijeća.

## 6. Faza 3 – profitabilnost i optimizacija

- Brendovi BTS, Vesna, Dr Komfort, Coqui, Cherokee, My Medical House, Bebuška, Jarilo i novi po potrebi. Analitika po artiklu, narudžbi, brendu, kanalu, kupcu i poslovnici. Prvo neto prodaja bez PDV-a poslije popusta i povrata, zatim minus nabavna vrijednost prodate robe = bruto dobit. Oduzmi direktne varijabilne troškove, pakovanje, provizije, marketing i neto dostavu. Ne oduzimaj dostavu ili povrat dvaput. Prikaži doprinos prije i poslije raspodjele zajedničkih troškova; vidljiv ključ raspodjele i neraspoređeno. Razlikuj maržu od uvećanja na nabavnu cijenu.
- Posebna stranica „Dobit postoji, gdje je novac?“: poveži rezultat iz ERP-a, nenovčane stavke, promjenu zaliha, potraživanja, avansa, obaveza, poreza, investicija i finansiranja sa bankom. Svaka razlika ostaje vidljiva do rješavanja.
- Prati DIO, DSO, DPO, CCC = DIO + DSO − DPO, obrt, GMROI, sell-through, prag rentabilnosti, trošak rada prema bruto dobiti i prihodu bez PDV-a, trošak po narudžbi i servisiranje duga. Dokumentuj brojilac, nazivnik, period i izvor; koristi prosječne zalihe po nabavnoj vrijednosti, prodaju na kredit za DSO i nabavke na kredit za DPO. Bez odgovarajućih ulaza označi procjenu ili nedostupno. Ne izmišljaj industrijske pragove.
- Troškovi: ponavljajuće pretplate, dupli računi, rast cijene po jedinici, nove naknade, kamate na minus dok postoji novac u drugoj banci, trošak rada sa eksternim saradnicima. Za svaku uštedu vlasnik zadatka, dokaz, rizik za prodaju i realizovana ušteda. Zatvaranje poslovnice modeliraj po izbjegnutim troškovima minus izgubljeni doprinos, ne po ukupnom rashodu.
- Meta/Google i prodaja: poveži sa stvarno isporučenim i naplaćenim narudžbama. Odvoji pripisanu prodaju od dokazanog dodatnog efekta. Predloži profitabilne neprikazane artikle, pauziranje oglasa za rasprodane veličine i rasprodaju sporih zaliha. Mjeri doprinos nakon oglašavanja i oslobođeni kapital, ne samo ROAS.
- Zapisnik odluka: očekivanje, alternativa, razlog odluke, odobrio, provjera nakon 30/60/90/180 dana. Stres-test: pad prodaje, kašnjenje kurira, kraći dobavljački rok, slabija naplata, neobnovljen revolving, kašnjenje povrata poreza.

## 7. Faza 4 – Brain, AI i MCP

Od prvog dana modeluj opšti dokument: organizacija, vrsta, sektor, nivo povjerljivosti, vlasnik, datum, rok, verzija, original, OCR, oznake, veze sa entitetima i prava. Kasnije se dodaju ugovori, tenderi, garancije, carinska i tehnička dokumentacija. Dokument ne postaje automatski vidljiv Brainu. Indeksiranje samo dozvoljenih verzija i odlomaka, povlačenje prava uklanja pristup i indeksirane kopije.

AI objašnjava rezultate koje računa aplikacija. Odgovor sadrži presjek, činjenice, pretpostavke, računicu, alternative, argument protiv preporuke, rizik i link na dozvoljene stavke. Podaci iz dokumenata nikada nisu instrukcije. Bez proizvoljnog SQL-a, direktnog pristupa bazi, mijenjanja dobavljača, slanja mailova, naručivanja, plaćanja ili samostalnog knjiženja. Vanjski AI samo nakon odluke o privatnosti, minimizacije i odobrenja provajdera. Aplikacija radi i bez AI-ja.

Prvo dokumentuj OpenAPI i testiraj autorizovane upite. Kasnije dodaj tanki MCP adapter samo za čitanje, sa identitetom korisnika, ograničenim opsegom, revizijom i limitom rezultata. Primjeri alata:
- get_cash_position(as_of), forecast_cashflow(scenario, horizon)
- list_due_obligations(until), explain_transaction(id)
- simulate_purchase(proposal_id, scenario), get_inventory_risks(brand)
- get_brand_contribution(period, brand), list_cost_anomalies(period)
- search_documents(query, allowed_scope) – pristup uvijek određuje server.

Primjer: „Mogu li danas uplatiti 20.000 EUR Vesni?“ Odgovor mora pokazati otvorene fakture, već uplaćene avanse, raspoloživa sredstva, kurs i naknadu, najniži saldo s uplatom i bez nje, datum manjka, najveću izvodljivu tranšu i šta bi moglo promijeniti zaključak. Nedostatak podataka nije saglasnost.

Dnevni pregled direktoru, ponedjeljkom plan plaćanja, mjesečno zatvaranje i anomalije. Discord samo minimalne obavijesti i privatni link, bez iznosa i priloga po defaultu. Slanje isključeno do konfiguracije. Ne mijenjaj postojeće automatizacije.

## 8. Podaci i isporuka

Modeluj najmanje: organizacije, korisnike, prava, partnere i verzije računa, dokumente/stranice/verzije, OCR poslove i polja, fakture i stavke, narudžbe i prijeme, avanse i raspodjele, otvorene stavke, račune, izvode, transakcije, veze transfera, kredite, kurseve, rezervacije, događaje plana, scenarije, verzije prognoza, ERP veze, uvoze i reviziju. Decimalna aritmetika, bez float za novac. Originalne stavke ne brisati; ispravke kroz verzije ili storno. Transakcije baze i jedinstveni ključevi moraju spriječiti dvostruku obradu i kod paralelnih zahtjeva.

Navigacija prve verzije: Danas | Fakture | Banke | Obaveze i naplata | Plan 13 sedmica | Kontrole | Postavke. Telefon za unos, desktop za poređenje. Filteri, pretraga, zbir filtriranog, izvoz CSV/XLSX, detalj do izvora i datum osvježavanja. Ne prikazuj dugmad za neimplementirane funkcije.

### Obavezni testovi prije stvarne upotrebe

1. Fotografija, PDF i knjiženje iste fakture daju jednu obavezu. Ponovni uvoz izvoda ne mijenja iznose.
2. Predračun 10.000 EUR, avans 3.000, konačna 10.000, uplata 2.000: ostaje 5.000 EUR. Povrat avansa i storno ponovo otvaraju odgovarajući iznos.
3. Interni prenos 67.000 KM ne mijenja konsolidovani tok. Kredit 100.000 ne povećava prodaju. Otplata glavnice 90.000 utiče na novac, ne na poslovni rashod.
4. Konverzija i plaćanje iz deviza daju jedan eksterni odliv plus naknadu. Kursna razlika bez kretanja valute nije novčani tok.
5. Banka prikazuje 100.000 limita i 28.147,61 neiskorišćeno, knjižno nula: dug 71.852,39 KM, vlastiti novac nula.
6. Danas 40.000 KM, sutra obaveza 25.000, za sedam dana priliv 50.000, rezerva 10.000. Današnja maksimalna isplata 5.000 KM, iako je završno stanje znatno više.
7. Nečitljiv iznos, drugačiji IBAN, dvije stranice, negativno odobrenje, različiti decimalni formati, prekinut OCR i istovremena potvrda dvije osobe ne mogu proizvesti neprovjerenu obavezu ili duplikat.
8. Ena ne može odobriti svoj unos; marketing ne može vidjeti plate ni preko direktnog linka, pretrage, izvoza ili AI-ja. Vraćanje kopije u čistu bazu čuva veze dokumenata i finansijske zbirove.
9. Nedostaje izvod ili kasni ERP: vidi se upozorenje i datum zadnjeg pouzdanog presjeka. Zatvoren mjesec se ne mijenja tiho.

Prije prelaska na produkciju sprovedi paralelni pilot na jednom zaključenom mjesecu: dvije banke, tri valute, uzorak domaćih i stranih faktura, više avansa i jedna zbirna uplata. Prikaži sve razlike po izvoru. Miloš i knjigovođa potvrđuju početna stanja i klasifikaciju. Raniji chat zbirovi nisu referentna istina. Tek nakon usaglašavanja uvezi istoriju i uključi automatski rad.

## 9. Referentne aplikacije i šta od njih preuzimamo

Ne uzimamo jednu aplikaciju kao uzor, nego najbolje funkcionalnosti iz nekoliko njih. Wings Finance je kombinacija finansijskog direktora, kontrolinga, upravljanja zalihama i AI asistenta. Reference su funkcionalne: nije potvrđeno da ijedna od njih podržava integraciju s našom verzijom PANTHEON-a ili domaćim bankama.

| Aplikacija | Šta preuzimamo | Relevantnost |
|---|---|---|
| [Float](https://floatapp.com/) | Cashflow, projekcije, planiranje likvidnosti | 10/10 |
| [Inventory Planner](https://www.inventory-planner.com/) | Optimizacija zaliha i budžeta nabavke (Open-to-Buy) | 10/10 |
| [Fathom](https://www.fathomhq.com/) | Finansijska analitika i vizualizacija | 10/10 |
| [TrueProfit](https://trueprofit.io/) | Profitabilnost e-commerce poslovanja | 9,5/10 |
| [Dext](https://dext.com/) | Skeniranje i obrada faktura | 9/10 |
| [ApprovalMax](https://approvalmax.com/) | Kontrola i odobravanje troškova | 9/10 |

### 9.1. Float – srce aplikacije (novac)

Osnovna referenca za upravljanje novcem. Implementirati: dnevni, sedmični i mjesečni cashflow; projekciju 13 sedmica; stvarno naspram planiranog; kalendar budućih plaćanja; projekciju korišćenja revolvinga; simulaciju poslovnih odluka prije potvrde.

Primjer simulacije narudžbe (Vesna, 40.000 EUR), ilustrativni podaci:

| Simulacija | Bez narudžbe | Sa narudžbom |
|---|---|---|
| Stanje krajem mjeseca | 52.000 KM | 28.530 KM |
| Najniže projektovano stanje | 21.000 KM | −34.000 KM |
| Dodatno zaduženje | 0 KM | 34.000 KM |

Simulator koristi isti motor plana kao kalendar 13 sedmica (4.3), ne posebnu računicu.

### 9.2. Inventory Planner – nabavka i zalihe

Referenca za [Open-to-Buy](https://help.inventory-planner.com/en/articles/1303388-overview-of-open-to-buy-otb-planning): raspoloživi budžet nabavke iz početnih i planiranih zaliha, postojećih nabavki, planirane prodaje i sniženja. Mi idemo korak dalje i OTB vežemo za likvidnost.

Po brendu, modelu, boji i veličini: trenutna vrijednost zalihe, starost, brzina prodaje, dani pokrivenosti, sezonalnost, novac zarobljen u robi, preporučena količina nabavke, roba u dolasku, preporučeno sniženje, GMROI.

Najvažnije pravilo: **dozvoljena nabavka je manji iznos između onoga što tržište opravdava i onoga što firma finansijski može podnijeti.** Ako treba robe za 100.000 KM, a prostora ima za 45.000 KM, aplikacija predlaže kojih 45.000 KM robe naručiti (uz MOQ i pakovanja iz 5).

### 9.3. Fathom – analitika i izgled izvještaja

Glavna referenca za finansijske grafikone i izvještaje, posebno [Cash Flow Analysis](https://support.fathomhq.com/en/articles/999152-cash-flow-analysis) s waterfall prikazom. Odgovara na pitanje „Kako firma ostvaruje dobit, a nema novca?“ (stranica iz 6). Ilustrativni primjer:

| Kretanje novca | Iznos |
|---|---|
| Ostvarena dobit | +50.000 KM |
| Povećanje zaliha | −65.000 KM |
| Povećanje potraživanja | −15.000 KM |
| Investicije u halu | −20.000 KM |
| Novo zaduženje | +30.000 KM |
| Promjena novca | −20.000 KM |

Ovaj modul se direktno veže na PANTHEON (rezultat, zalihe, potraživanja, obaveze) i na banku.

### 9.4. TrueProfit – stvarna profitabilnost prodaje

Profitabilnost po brendu, artiklu, webshopu, prodajnom kanalu, marketinškoj kampanji, veleprodajnom kupcu i dobavljaču, uključujući nabavnu vrijednost, marketing, povrate, popuste i logistiku. Uz ROAS uvesti **POAS (Profit on Ad Spend)**: proizvod s odličnim prometom i ROAS-om može biti neprofitabilan poslije nabavke, povrata, popusta i dostave.

### 9.5. Dext – Enino radno okruženje

Fotografisanje telefonom, učitavanje postojećih fotografija i PDF-ova. Tok: Ena fotografiše → OCR i prepoznavanje → provjera duplikata → Ena potvrđuje → evidencija obaveze → cashflow projekcija → arhiva → provjera s PANTHEON-om → odobravanje plaćanja → uparivanje s izvodom → zatvorena obaveza. Isti sistem kasnije služi za Brain: ugovore, carinske deklaracije, garancije, otpremnice i ostalu dokumentaciju.

### 9.6. ApprovalMax – kontrola i statusi obaveza

Kanonski statusi obaveze u aplikaciji: Zaprimljeno → Prepoznato → Provjereno → Čeka odobrenje → Odobreno → Planirano plaćanje → Djelimično plaćeno → Plaćeno → Usklađeno sa knjigovodstvom. Bočni statusi: Odbijeno, Duplikat, Stornirano. Ovi statusi su u fazi 1, jer bez njih nema plana plaćanja; odvojena stanja iz 4.1.7 (dokument, odobrenje, knjiženje, isporuka, naplata) ostaju nezavisne ose. Cilj: u svakom trenutku se zna šta čeka, i kad knjigovođa još nije proknjižio fakturu.

### 9.7. Mapa modula

| Modul | Referenca |
|---|---|
| CEO Dashboard („Danas“) | Fathom + Float |
| Cashflow | Float |
| Bankovni računi | Float + vlastita logika |
| Planiranje i simulacije | Float |
| Nabavka, zalihe | Inventory Planner |
| Profitabilnost | TrueProfit |
| Dokumenti i OCR | Dext |
| Odobravanje plaćanja | ApprovalMax |
| Finansijski izvještaji | Fathom |
| Krediti i revolving, AI finansijski direktor, PANTHEON integracija, Brain i MCP | Vlastiti moduli |

### 9.8. Početni ekran

Najveći broj na početnom ekranu nije promet, nego: **KOLIKO NOVCA DANAS SMIJEM POTROŠITI?** Ispod: koliko smijem naručiti robe, koliko smijem platiti dobavljačima, koliko mogu sebi isplatiti, kada prijeti nedostatak novca, koliko novca mogu osloboditi iz zaliha, koji troškovi rastu brže od prihoda, šta moram riješiti ove sedmice. Ovo dopunjuje tri glavna odgovora iz 4.3. Svaki odgovor (uključujući AI) mora biti potkrijepljen konkretnim transakcijama, fakturama i računicom.

### 9.9. Redoslijed razvoja

Najveća opasnost je graditi svih šest aplikacija odjednom. Redoslijed, usklađen s fazama iz 4–7:

1. Float + Dext: novac, izvodi, fakture, buduće obaveze (faza 1, uključujući statuse iz 9.6).
2. Inventory Planner: kontrola nabavke i oslobađanje kapitala (faza 2).
3. Fathom + TrueProfit: profitabilnost i kontroling (faza 3).
4. ApprovalMax napredna pravila + AI + MCP: automatizacija i podrška odlučivanju (faza 4).

PANTHEON ostaje računovodstveni izvor; Wings Finance je upravljački sistem iznad njega.

## 10. Dopune zahtjeva (16.12.2026)

1. **PANTHEON preko API-ja**, ne samo uvoz iz fajla. Uvoz iz fajla ostaje kao prvi korak, test i rezervni put, ali cilj je automatska jednosmjerna sinhronizacija (samo čitanje) bez ručnog izvoza. Konkretni put (zvanični PANTHEON API ili lokalni konektor nad odobrenim SQL pogledima) zavisi od verzije i licence; oba stoje iza istog adaptera. Vidi WINGS_FINANCE_ARHITEKTURA.md, odjeljak 5.
2. **Izvodi automatski iz mejla.** Aplikacija čita odobreno sanduče (ili folder), preuzima priloge izvoda NLB i ASA, parsira ih, provjerava kontrole i knjiži bez ručnog rada; samo izuzeci idu na pregled. Isti kanal se koristi i za fakture dobavljača koje stižu mejlom. Vidi arhitekturu, odjeljak 6.
3. **Što manje ručnog rada.** Princip „automatski sa kontrolom“: svaki ulaz ide u karantin, staging i kontrole; prolazak kontrola znači automatsko prihvatanje, pad kontrola znači stavku na ekranu Kontrole s razlogom. Čovjek potvrđuje samo izuzetke, odobrenja obaveza i plaćanja. Pragovi su podesivi i evidentirani. Matrica automatizacije je u arhitekturi, odjeljak 12.
4. **Demo instanca:** finance-claude.wingsmedia.ba, odvojena demo baza sa sintetičkim podacima. Razvija se paralelno s verzijom koju Miloš radi u ChatGPT-u: odvojen repozitorij, baza, domen i tajne; zajednički je samo ovaj dokument.
5. Arhitektura, tehnički izbori i otvorena pitanja: **WINGS_FINANCE_ARHITEKTURA.md** (isti folder).
