# PANTHEON: šta treba Wings Financeu i kako to dobiti

Za: Miloša (ima pristup bazi WINGSMEDIA na SERVER\DATALAB), Tarika i Iliju.
Pravilo: aplikacija iz PANTHEON-a samo čita. Ništa se ne piše u ERP, baza se ne otvara prema internetu, korisnik za čitanje vidi samo poglede koje mi odobrimo.

## 1. Korak odmah: istraživanje šeme (pošalji rezultate)

Pokreni u SSMS nad bazom WINGSMEDIA i sačuvaj svaki rezultat kao CSV (desni klik na rezultat → Save Results As). Ovi upiti ništa ne mijenjaju i ne pretpostavljaju nazive PANTHEON tabela.

```sql
-- 1a. Sve tabele sa brojem redova
SELECT s.name AS shema, t.name AS tabela, SUM(p.rows) AS redova
FROM sys.tables t
JOIN sys.schemas s ON s.schema_id = t.schema_id
JOIN sys.partitions p ON p.object_id = t.object_id AND p.index_id IN (0,1)
GROUP BY s.name, t.name
ORDER BY redova DESC;
```

```sql
-- 1b. Svi pogledi
SELECT s.name AS shema, v.name AS pogled
FROM sys.views v JOIN sys.schemas s ON s.schema_id = v.schema_id
ORDER BY 1, 2;
```

```sql
-- 1c. Sve kolone (veliki rezultat, to je u redu)
SELECT TABLE_SCHEMA, TABLE_NAME, ORDINAL_POSITION, COLUMN_NAME, DATA_TYPE,
       CHARACTER_MAXIMUM_LENGTH, NUMERIC_PRECISION, NUMERIC_SCALE, IS_NULLABLE
FROM INFORMATION_SCHEMA.COLUMNS
ORDER BY TABLE_SCHEMA, TABLE_NAME, ORDINAL_POSITION;
```

```sql
-- 1d. Strani ključevi (veze među tabelama)
SELECT fk.name AS veza,
       OBJECT_NAME(fk.parent_object_id) AS iz_tabele,
       COL_NAME(fkc.parent_object_id, fkc.parent_column_id) AS iz_kolone,
       OBJECT_NAME(fk.referenced_object_id) AS u_tabelu,
       COL_NAME(fkc.referenced_object_id, fkc.referenced_column_id) AS u_kolonu
FROM sys.foreign_keys fk
JOIN sys.foreign_key_columns fkc ON fkc.constraint_object_id = fk.object_id
ORDER BY 2, 1;
```

```sql
-- 1e. Verzija servera i baze
SELECT @@VERSION AS sql_server, DB_NAME() AS baza, SUSER_SNAME() AS prijavljen;
```

Uz to mi pošalji: verziju i ediciju PANTHEON-a (Pomoć → O programu), spisak modula koji se koriste (robno, POS, plate, osnovna sredstva), broj poslovnica i magacina, i da li je jedna firma ili više u istoj bazi.

Kad dobijem 1a–1e, pišem konkretne upite za uzorke (partneri, ulazne i izlazne fakture sa stavkama, otvorene stavke, avansi, prijemi, kursna lista, zaključani periodi) i definicije pogleda iz koraka 3. Nazive tabela ne pogađam unaprijed: codex to zabranjuje, a pogrešno mapiranje je skuplje od jednog dana čekanja.

### 1.1 Šta je istraživanje pokazalo (16.12.2026)

- Rezultati 1a–1d primljeni: SQL Server 2022, baza WINGSMEDIA, tabele `dbo.tHE_*` i `dbo.tPA_*`.
- Dokumenti su u `tHE_Move` (zaglavlje) i `tHE_MoveItem` (stavke), narudžbe u `tHE_Order` i `tHE_OrderItem`, partneri u `tHE_SetSubj`, kursna lista u `tHE_SetFXRate`, vrste dokumenata u `tPA_SetDocType`. Vrijeme izmjene je `adTimeChg`, stabilni ID je `anQId`.
- **Glavna knjiga je prazna** (`tHE_AcctTrans` i `tHE_AcctTransItem` imaju 0 redova), kao i bankovni izvodi (`tDE_BankStmnt*`). Otvorene stavke, zaključani periodi i bruto bilans zato ne mogu doći iz ove baze.
- **Odluka (Miloš, 16.12.2026):** knjigovodstvo vodi vanjski knjigovođa u drugom programu. Otvorene stavke vodi sama aplikacija: fakture iz PANTHEON-a minus uplate i isplate iz bankovnih izvoda (i gotovina/kartice, ako ih PANTHEON bilježi uz dokument). Stanje knjigovođe služi samo za poređenje; razlika se prikazuje, ništa se ne mijenja tiho. Pogledi `wf.otvorene_stavke` i `wf.zakljucani_periodi` se zato ne prave.
- Za početak treba datum presjeka i spisak otvorenih stavki knjigovođe na taj dan: starije fakture čije uplate nisu u uvezenim izvodima inače bi izgledale neplaćene.
- Koja vrsta dokumenta je faktura, prijem ili POS račun ne vidi se iz šeme. To daje upit `connector/istrazivanje-dokumenti.sql` (rezultat `2a`); bez njega se pogledi za fakture ne pišu.

### 1.2 Vrste dokumenata (rezultat 2a, 16.12.2026)

| Vrste | Šta je | Kako se koristi |
|---|---|---|
| 3000, 3400, 3600 | veleprodaja, maloprodaja na fakturu, usluge | potraživanja, `wf.izlazne_fakture` |
| 3020, 3040, 3051 | povrat veleprodaje, knjižno odobrenje, finansijski KO/KT (negativni iznosi) | `credit_note` u istom pogledu; povrat je vezan na fakturu (`tHE_LinkMoveMove`, tip `MS`) |
| 3200–3207 | POS i web maloprodaja, preko 70.000 računa | nisu potraživanja po kupcu; ne šalju se pojedinačno |
| 1000, 1010 | prijemi robe, domaći i uvoz | nisu fakture dobavljača: broj dobavljača (`acDoc1`) ima 25 od 184. Ne pretvaraju se u obaveze jer bi se duplirale s fakturama iz Dokumenata |
| 1200 | računi troškova | jedan dokument; troškovi se ne vode u PANTHEON-u |
| 2xxx, 9xxx, 1Vxx, 3Mxx, 351x | prenosi, promjene cijena, inventure | interni, ne šalju se |

- Status `P` = potvrđen, `N` = nepotvrđen. Šalju se samo potvrđeni, osim 3040, 3051 i 3600 koji ostaju nepotvrđeni i kad su gotovi.
- Oznaka valute u PANTHEON-u je `KM`, u aplikaciji `BAM`.
- Plaćanja nisu zabilježena ni na jednom dokumentu (`anPaid*` = 0).
- **Kursna lista se ne preuzima:** isti kurs stoji za svaki dan od 2011. do 2049. (USD 1,445337). Stvarni kurs USD mora doći iz drugog izvora.
- Obrisan dokument pogled ne vidi; to se otkriva poređenjem cijelog spiska ID-eva svakih sat vremena (`MissingInErp`).
- **Prava baza, 2026. (16.12.2026):** 1.628 faktura 3000 za 437 kupaca, 74 povrata (71 vezan), 4 odobrenja 3051, 2 fakture 3600; jedna faktura bez partnera, dvije s iznosom nula.
- **Rok (Miloš, 16.12.2026):** prodaja je uglavnom avansna, pa je rok isti dan (1.308 faktura) tačan i ne dodaje se odgoda. Izuzeci su obuća Vesna i tenderi: radnici upisuju stvarni rok, a za kupca se na Naplati može upisati dogovoreni broj dana, koji važi samo kad je na dokumentu isti dan.
- **Gotovina (Miloš, 16.12.2026):** sve 54 fakture s oznakom „gotovina“ su greška, trebalo je žiralno. Oznaka načina plaćanja se zato ne koristi: faktura je plaćena tek kad uplata stigne na izvod.
- **Pravi podaci idu u posebnu, praznu aplikaciju** (`php artisan app:setup`), ne na demo. Prema CODEX-u ne smije biti na istom hosting nalogu kao webshopovi.
- Pogledi za probu: `connector/wf-pogledi.sql`, samo na WINGSMEDIA_TEST.

## 2. Šta mi treba od API-ja (ako ga praviš sutra)

Dovoljno je čitanje. Za svaki skup treba filtriranje po vremenu izmjene i stabilni ID zapisa, da sinhronizacija bude inkrementalna i ponovljiva.

| Skup | Polja koja moraju postojati | Filter |
|---|---|---|
| Partneri | ID, naziv, JIB, PDV broj, adresa, država, kupac/dobavljač, računi (IBAN), vrijeme izmjene | izmijenjeno od |
| Ulazne fakture (zaglavlje) | ID, broj, vrsta dokumenta, partner ID, datum dokumenta, datum dospijeća, valuta, kurs, osnovica, PDV, ukupno, status, povezani predračun/avans, vrijeme izmjene, storno oznaka | izmijenjeno od, datum od/do |
| Stavke ulaznih faktura | ID, faktura ID, šifra artikla, naziv, količina, jedinica, cijena, rabat, PDV stopa, iznos, magacin | faktura ID |
| Izlazne fakture + stavke | isto kao ulazne, plus kanal/poslovnica | isto |
| Otvorene stavke | partner ID, dokument ID, dospijeće, iznos, plaćeno, ostatak, valuta | na dan |
| Avansi i zatvaranja | avans ID, partner, iznos, povezani dokumenti | izmijenjeno od |
| Prijemi i narudžbe | ID, broj, partner, datum, stavke sa količinama | izmijenjeno od |
| Kursna lista | datum, valuta, kurs, izvor | datum od |
| Zaključani periodi | period, zaključan od, ko | svi |
| Zbirovi bruto bilansa | konto, period, duguje, potražuje, saldo | period |

Tehnički: HTTPS, autentikacija tokenom ili basic nalogom samo za čitanje, JSON, paginacija, i dokument ili primjer poziva za svaki skup. Ako API ne može dati polje, bolje da polje nedostaje nego da vrati nulu.

## 3. Alternativa ili dopuna: pogledi i korisnik samo za čitanje

Ako je lakše od API-ja, ili za skupove koje API ne pokriva. Pogledi idu u posebnu šemu `wf`, korisnik ima SELECT samo na toj šemi. Definicije pogleda šaljem nakon koraka 1.

```sql
USE WINGSMEDIA;
CREATE SCHEMA wf AUTHORIZATION dbo;
CREATE LOGIN wings_finance_ro WITH PASSWORD = '<jaka lozinka, nikad u chat>', CHECK_POLICY = ON;
CREATE USER wings_finance_ro FOR LOGIN wings_finance_ro;
GRANT SELECT ON SCHEMA::wf TO wings_finance_ro;
-- namjerno: bez prava na dbo i bez prava pisanja
```

Kolone koje pogledi moraju vratiti (nazivi kolona su ugovor s aplikacijom; iz kojih PANTHEON tabela se pune, odredićemo nakon koraka 1). Svaki pogled ima `source_id` (stabilan ID zapisa, tekst), `modified_at` (datetime) i po potrebi `source_version`. Nepoznato polje je NULL, nikad 0.

| Pogled | Kolone |
|---|---|
| `wf.partneri` | `source_id`, `name`, `tax_id` (JIB), `vat_id`, `address`, `country`, `email`, `is_supplier` (0/1), `is_customer` (0/1), `modified_at`, `source_version` |
| `wf.kursna_lista` | `source_id` (npr. `2026-12-15-USD`), `date`, `currency`, `rate_to_bam`, `modified_at` |
| `wf.ulazne_fakture` | `source_id`, `number`, `type` (`invoice`, `proforma`, `advance`, `credit_note`), `partner_source_id`, `issue_date`, `due_date`, `currency`, `fx_rate`, `net_amount`, `tax_amount`, `gross_amount`, `cancelled` (0/1), `order_reference`, `project`, `brand`, `modified_at`, `source_version` |
| `wf.izlazne_fakture` | isto kao ulazne, plus `channel` (poslovnica/kanal) |
| `wf.otvorene_stavke` | `source_id`, `partner_source_id`, `document_source_id` (= `source_id` fakture), `due_date`, `amount`, `paid`, `remaining`, `currency`, `as_of`, `modified_at` |
| `wf.zakljucani_periodi` | `source_id`, `period_start`, `period_end`, `locked_at`, `locked_by`, `modified_at` |

Šta aplikacija radi s tim: partnere i kurseve preuzima; fakturu iz ERP-a koja u aplikaciji ne postoji upisuje (izlazna kao odobreno potraživanje, ulazna kao zaprimljenu obavezu); fakturu koja postoji povezuje po partneru, broju i godini i poredi iznos, valutu, rok i storno; otvorenu stavku poredi s otvorenim iznosom u aplikaciji. Svaka razlika ostaje na ekranu Kontrole dok je neko ne riješi; ERP nikad tiho ne mijenja zapis u aplikaciji.

## 4. Kako podaci stižu do aplikacije

Server s PANTHEON-om je u lokalnoj mreži i ne otvara se prema internetu. Mali konektor (PowerShell skripta kao zakazani zadatak na Windows računaru koji vidi SERVER\DATALAB, bez instalacije) svakih 5 minuta čita inkrement iz API-ja ili pogleda `wf.*`, pakuje JSON, potpisuje ga tajnim ključem i šalje na `https://finance-claude.wingsmedia.ba/api/v1/erp/packages`. Aplikacija provjerava potpis i redoslijed, pamti svaki paket (ponovljeno slanje ne pravi duplikate), mapira zapise i razlike stavlja na ekran Kontrole. Konektor i format paketa su u repozitoriju pod `connector/` (nastaje u ciklusu 1).

## 5. Šta se radi kasnije

Faza 2: magacini, zalihe po lokaciji, nabavna vrijednost prodate robe, POS, pouzeća. Faza 3: plate u zbiru, investicije, krediti, rezultat. Uz svaki skup: način knjiženja POS-a, pouzeća, rabata, carine, povrata i početnih salda, i ko rješava razliku između aplikacije i knjigovodstva.

## 6. Ispravka načina plaćanja, 17.12.2026

Miloš je na pravoj bazi sam pokrenuo `connector/ispravka-jedne-fakture.sql` (26-3000-001614) i `connector/ispravka-preostalih.sql` (53 fakture): `acPayMethod` s `1` (gotovina) na `2` (virmansko). Iznosi i PDV isti; nijedna nije imala red u naplati, blagajni ni fiskalizaciji. Aplikacija i dalje ne piše u PANTHEON. Za vraćanje, brojevi 26-3000-:

000012, 000028, 000065, 000066, 000076, 000078, 000123, 000138, 000209, 000212, 000310, 000335, 000346, 000378, 000393, 000503, 000540, 000614, 000688, 000759, 000760, 000761, 000762, 000799, 000879, 000907, 000969, 001011, 001074, 001116, 001117, 001126, 001147, 001148, 001156, 001279, 001353, 001355, 001365, 001372, 001390, 001488, 001489, 001506, 001508, 001530, 001531, 001533, 001547, 001571, 001574, 001597, 001613, 001614

## 7. Dnevni pazar radnji (odluka Miloša, 17.12.2026)

Obavezno: gotovina i kartice iz radnji su stvaran priliv. Gotovina se polaže jednom sedmično za prethodnu sedmicu, nekad drugačije zavisno od obaveza; iz kase se ništa ne troši. Šalju se dnevni zbirovi po radnji i načinu plaćanja, ne pojedinačni računi. Pazar je novac na putu dok se ne poveže s uplatom na izvodu i ne ulazi u stanje računa. Prvo upit `connector/istrazivanje-pazar.sql`.

## 8. Prvi uvoz i ispravka iznosa (17.12.2026)

Veza radi od 17.12.2026. u 00:31: 1.306 partnera, 1.708 faktura. Prvi uvoz je iznose s četiri decimale pročitao 10.000 puta veće (`468.5000` kao hiljade). Ispravljeno u `Money::parse` i `Money::fromMachine`, a uvezene fakture komandom `erp:repair-amounts --apply` (iz sačuvanog ERP zapisa, uz reviziju). Dok izvodi od početka 2026. nisu uvezeni, sve fakture izgledaju neplaćene.
