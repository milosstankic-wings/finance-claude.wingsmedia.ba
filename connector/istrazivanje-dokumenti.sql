/*
  Wings Finance: drugi pregled PANTHEON baze, SAMO ČITANJE.
  Ništa ne mijenja u bazi. Rezultat je jedna tabela: brojevi dokumenata po vrstama, šifarnici i definicije
  nekoliko PANTHEON-ovih pogleda. Nema naziva kupaca i dobavljača, iznosa, ni brojeva računa.

  Pokretanje: SSMS, baza WINGSMEDIA, Execute. Zatim desni klik na rezultat, "Save Results As...", CSV, ime 2a.
*/
SET NOCOUNT ON;
SET TRANSACTION ISOLATION LEVEL READ UNCOMMITTED; -- ne zaključava dokumente dok ljudi rade

DECLARE @r TABLE (
    rb int IDENTITY(1,1),
    dio varchar(30) COLLATE DATABASE_DEFAULT,
    kljuc nvarchar(200) COLLATE DATABASE_DEFAULT,
    naziv nvarchar(400) COLLATE DATABASE_DEFAULT NULL,
    broj bigint NULL,
    detalj nvarchar(max) COLLATE DATABASE_DEFAULT NULL
);

-- 1. Vrste dokumenata u prometu (fakture, prijemi, kasa...)
INSERT INTO @r (dio, kljuc, naziv, broj, detalj)
SELECT 'promet_vrste', m.acDocType, MAX(d.acName), COUNT_BIG(*),
       CONCAT('skup=', MAX(d.acSetOf), '; tip=', MAX(d.acType), '; vrsta=', MAX(d.acTypeOfDoc), '; interni=', MAX(d.acIsInternalMovmnt),
              '; od=', CONVERT(varchar(10), MIN(m.adDate), 120), '; do=', CONVERT(varchar(10), MAX(m.adDate), 120),
              '; izdavalaca=', COUNT(DISTINCT m.anIssuerQId), '; primalaca=', COUNT(DISTINCT m.anReceiverQId),
              '; bez_dospijeca=', SUM(CASE WHEN m.adDateDue IS NULL THEN 1 ELSE 0 END),
              '; bez_izmjene=', SUM(CASE WHEN m.adTimeChg IS NULL THEN 1 ELSE 0 END),
              '; bez_unosa=', SUM(CASE WHEN m.adTimeIns IS NULL THEN 1 ELSE 0 END),
              '; doc1=', SUM(CASE WHEN m.acDoc1 <> '' THEN 1 ELSE 0 END),
              '; negativnih=', SUM(CASE WHEN m.anForPay < 0 THEN 1 ELSE 0 END),
              '; paid2=', SUM(CASE WHEN m.anPaid2 <> 0 THEN 1 ELSE 0 END),
              '; paidAcct=', SUM(CASE WHEN m.anPaidAcct <> 0 THEN 1 ELSE 0 END),
              '; paidCashReg=', SUM(CASE WHEN m.anPaidCashReg <> 0 THEN 1 ELSE 0 END),
              '; paidPrepay=', SUM(CASE WHEN m.anPaidPrepayment <> 0 THEN 1 ELSE 0 END),
              '; knjizeno=', SUM(CASE WHEN m.acPosted = 'T' THEN 1 ELSE 0 END))
FROM dbo.tHE_Move m
LEFT JOIN dbo.tPA_SetDocType d ON d.acDocType = m.acDocType
GROUP BY m.acDocType;

-- 2. Valute po vrsti dokumenta: da li je iznos u KM ili u valuti dokumenta
INSERT INTO @r (dio, kljuc, broj, detalj)
SELECT 'promet_valute', CONCAT(m.acDocType, ' / ', m.acCurrency), COUNT_BIG(*),
       CONCAT('kurs_min=', MIN(m.anFXRate), '; kurs_max=', MAX(m.anFXRate),
              '; valuta_jednaka_iznosu=', SUM(CASE WHEN m.anCurrValue = m.anForPay THEN 1 ELSE 0 END),
              '; valuta_nula=', SUM(CASE WHEN m.anCurrValue = 0 THEN 1 ELSE 0 END),
              '; osnovica_plus_pdv=', SUM(CASE WHEN ABS(m.anVATBase + m.anVAT - m.anForPay) < 0.05 THEN 1 ELSE 0 END),
              '; vrijednost_plus_pdv=', SUM(CASE WHEN ABS(m.anValue + m.anVAT - m.anForPay) < 0.05 THEN 1 ELSE 0 END),
              '; kurs_puta_valuta=', SUM(CASE WHEN ABS(m.anCurrValue * m.anFXRate - m.anForPay) < 0.05 THEN 1 ELSE 0 END))
FROM dbo.tHE_Move m
GROUP BY m.acDocType, m.acCurrency;

-- 3. Statusi i storno
INSERT INTO @r (dio, kljuc, broj)
SELECT 'promet_statusi', CONCAT(m.acDocType, ' / status ', m.acVerifyStatus, ' / storno ', ISNULL(m.acStornoType, '-')), COUNT_BIG(*)
FROM dbo.tHE_Move m
GROUP BY m.acDocType, m.acVerifyStatus, m.acStornoType;

INSERT INTO @r (dio, kljuc, naziv)
SELECT 'nazivi_statusa', CONCAT(s.acDocType, ' / ', s.acStatus), s.acName
FROM dbo.tPA_SetDocTypeStat s
WHERE EXISTS (SELECT 1 FROM dbo.tHE_Move m WHERE m.acDocType = s.acDocType)
   OR EXISTS (SELECT 1 FROM dbo.tHE_Order o WHERE o.acDocType = s.acDocType);

-- 4. Veze među dokumentima (avans, storno, prijem i faktura)
INSERT INTO @r (dio, kljuc, broj)
SELECT 'veze_prometa', CONCAT(SUBSTRING(l.acKey, 3, 4), ' -> ', SUBSTRING(l.acLnkKey, 3, 4), ' / tip ', l.acType, ' ', l.acTypeA, ' ', l.acTypeB), COUNT_BIG(*)
FROM dbo.tHE_LinkMoveMove l
GROUP BY SUBSTRING(l.acKey, 3, 4), SUBSTRING(l.acLnkKey, 3, 4), l.acType, l.acTypeA, l.acTypeB;

INSERT INTO @r (dio, kljuc, broj)
SELECT 'veze_kase', CONCAT(SUBSTRING(l.acKey, 3, 4), ' -> ', SUBSTRING(l.acLnkKey, 3, 4), ' / tip ', l.acType), COUNT_BIG(*)
FROM dbo.tHE_LinkMoveCashReg l
GROUP BY SUBSTRING(l.acKey, 3, 4), SUBSTRING(l.acLnkKey, 3, 4), l.acType;

-- 5. Načini plaćanja
INSERT INTO @r (dio, kljuc, naziv, broj)
SELECT 'nacini_placanja', CONCAT(m.acDocType, ' / ', m.acPayMethod), MAX(p.acName), COUNT_BIG(*)
FROM dbo.tHE_Move m
LEFT JOIN dbo.tHE_SetPayMet p ON p.acPayMethod = m.acPayMethod
GROUP BY m.acDocType, m.acPayMethod;

-- 6. Narudžbe
INSERT INTO @r (dio, kljuc, naziv, broj, detalj)
SELECT 'narudzbe', CONCAT(o.acDocType, ' / status ', o.acStatus, ' / zavrsena ', ISNULL(o.acFinished, '-')), MAX(d.acName), COUNT_BIG(*),
       CONCAT('skup=', MAX(d.acSetOf), '; tip=', MAX(d.acType), '; od=', CONVERT(varchar(10), MIN(o.adDate), 120), '; do=', CONVERT(varchar(10), MAX(o.adDate), 120))
FROM dbo.tHE_Order o
LEFT JOIN dbo.tPA_SetDocType d ON d.acDocType = o.acDocType
GROUP BY o.acDocType, o.acStatus, o.acFinished;

-- 7. Partneri: samo brojevi popunjenih polja
INSERT INTO @r (dio, kljuc, broj, detalj)
SELECT 'partneri', CONCAT('kupac ', ISNULL(s.acBuyer, '-'), ' / dobavljac ', ISNULL(s.acSupplier, '-'), ' / skladiste ', ISNULL(s.acWarehouse, '-'), ' / odjel ', ISNULL(s.acDept, '-')), COUNT_BIG(*),
       CONCAT('aktivnih=', SUM(CASE WHEN s.acActive = 'T' THEN 1 ELSE 0 END), '; acCode=', SUM(CASE WHEN s.acCode <> '' THEN 1 ELSE 0 END),
              '; acRegNo=', SUM(CASE WHEN s.acRegNo <> '' THEN 1 ELSE 0 END), '; acJIBCode=', SUM(CASE WHEN s.acJIBCode <> '' THEN 1 ELSE 0 END),
              '; acName2=', SUM(CASE WHEN s.acName2 <> '' THEN 1 ELSE 0 END), '; fizickih=', SUM(CASE WHEN s.acNaturalPerson = 'T' THEN 1 ELSE 0 END),
              '; bez_izmjene=', SUM(CASE WHEN s.adTimeChg IS NULL THEN 1 ELSE 0 END))
FROM dbo.tHE_SetSubj s
GROUP BY s.acBuyer, s.acSupplier, s.acWarehouse, s.acDept;

-- 8. Kursna lista
INSERT INTO @r (dio, kljuc, broj, detalj)
SELECT 'kursna_lista', CONCAT(f.acBank, ' / ', f.acCurrency), COUNT_BIG(*),
       CONCAT('od=', CONVERT(varchar(10), MIN(f.adDate), 120), '; do=', CONVERT(varchar(10), MAX(f.adDate), 120),
              '; min=', MIN(f.anFXRate), '; max=', MAX(f.anFXRate), '; jedinica=', MAX(c.anUnit))
FROM dbo.tHE_SetFXRate f
LEFT JOIN dbo.tHE_SetCurrency c ON c.acCurrency = f.acCurrency
WHERE f.acCurrency IN ('EUR', 'USD', 'GBP', 'CHF', 'RSD', 'HRK', 'CNY', 'BAM', 'KM')
GROUP BY f.acBank, f.acCurrency;

-- 9. Glavna knjiga: potvrda da li se ovdje knjiži
INSERT INTO @r (dio, kljuc, broj) SELECT 'glavna_knjiga', 'tHE_AcctTrans', COUNT_BIG(*) FROM dbo.tHE_AcctTrans;
INSERT INTO @r (dio, kljuc, broj) SELECT 'glavna_knjiga', 'tHE_AcctTransItem', COUNT_BIG(*) FROM dbo.tHE_AcctTransItem;

-- 10. Kako PANTHEON sam određuje prodaju i nabavku
INSERT INTO @r (dio, kljuc, detalj)
SELECT 'definicija_pogleda', v.name, REPLACE(REPLACE(OBJECT_DEFINITION(v.object_id), CHAR(13), ''), CHAR(10), N' ¶ ')
FROM sys.views v
WHERE v.name IN ('vZE_SalesMove', 'vZE_PurchMove', 'vZE_SalesMoveItem', 'vHE_MoveOut');

INSERT INTO @r (dio, kljuc, detalj)
SELECT 'vrste_skupovi', CONCAT(k.acSetOf, ' / ', k.acType), CONCAT('koren=', k.acRoot, '; uslov=', k.acWhere)
FROM dbo.tPA_SysDocTypeOfKind k;

INSERT INTO @r (dio, kljuc, naziv)
SELECT 'okruzenje', DB_NAME(), CONCAT('nivo kompatibilnosti ', d.compatibility_level, '; kolacija ', d.collation_name)
FROM sys.databases d WHERE d.database_id = DB_ID();

SELECT dio, kljuc, naziv, broj, detalj FROM @r ORDER BY rb;
