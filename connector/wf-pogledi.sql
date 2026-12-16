/*
  Wings Finance: pogledi za čitanje iz PANTHEON-a (šema wf). Za sada samo za probnu bazu WINGSMEDIA_TEST.
  Pravi šemu wf i dva pogleda, pa ispisuje tabelu s brojevima za provjeru. PANTHEON tabele i podatke ne mijenja.
  Ponovno pokretanje je bezbjedno. Uklanjanje: DROP VIEW wf.izlazne_fakture; DROP VIEW wf.partneri; DROP SCHEMA wf;
*/
USE WINGSMEDIA_TEST;
GO
IF DB_NAME() <> 'WINGSMEDIA_TEST'
BEGIN
    RAISERROR('Ovo se pokrece samo na bazi WINGSMEDIA_TEST. Nista nije uradjeno.', 16, 1);
    SET NOEXEC ON;
END
GO
IF SCHEMA_ID('wf') IS NULL EXEC('CREATE SCHEMA wf AUTHORIZATION dbo');
GO
-- Partneri bez internih skladišta i odjela
CREATE OR ALTER VIEW wf.partneri AS
SELECT CAST(s.anQId AS varchar(20)) AS source_id,
       COALESCE(NULLIF(LTRIM(RTRIM(s.acName2)), ''), s.acSubject) AS name,
       NULLIF(LTRIM(RTRIM(s.acJIBCode)), '') AS tax_id,
       NULLIF(LTRIM(RTRIM(s.acCode)), '') AS vat_id,
       NULLIF(LTRIM(RTRIM(CONCAT(NULLIF(LTRIM(RTRIM(s.acAddress)), ''), ', ' + NULLIF(LTRIM(RTRIM(s.acPost)), ''), ' ' + NULLIF(LTRIM(RTRIM(p.acName)), '')))), '') AS address,
       (SELECT TOP (1) NULLIF(LEFT(c.acISOCode, 2), '') FROM dbo.tHE_SetCountry c WHERE c.acCountry = s.acCountry AND s.acCountry <> '') AS country,
       CASE WHEN s.acSupplier = 'T' THEN 1 ELSE 0 END AS is_supplier,
       CASE WHEN s.acBuyer = 'T' THEN 1 ELSE 0 END AS is_customer,
       COALESCE(s.adTimeChg, s.adTimeIns, CAST('20000101' AS datetime)) AS modified_at
FROM dbo.tHE_SetSubj s
LEFT JOIN dbo.tHE_SetPostCode p ON p.acPost = s.acPost AND s.acPost <> ''
WHERE s.acSubject <> '' AND ISNULL(s.acWarehouse, 'F') <> 'T' AND ISNULL(s.acDept, 'F') <> 'T';
GO
/*
  Izlazne fakture pravnim licima od 1.1.2026: veleprodaja, povrati, knjižna odobrenja, usluge.
  POS i web maloprodaja (32xx) nisu ovdje: to nisu potraživanja po kupcu.
  Nepotvrđene se preskaču, osim vrsta koje se kod vas nikad ne potvrđuju (3040, 3051, 3600).
*/
CREATE OR ALTER VIEW wf.izlazne_fakture AS
SELECT CAST(m.anQId AS varchar(20)) AS source_id,
       COALESCE(NULLIF(LTRIM(RTRIM(m.acKeyView)), ''), CONCAT(LEFT(m.acKey, 2), '-', SUBSTRING(m.acKey, 3, 4), '-', RIGHT(m.acKey, 6))) AS number,
       CASE WHEN m.anForPay < 0 THEN 'credit_note' ELSE 'invoice' END AS type,
       CAST(m.anReceiverQId AS varchar(20)) AS partner_source_id,
       CONVERT(char(10), m.adDateInv, 23) AS issue_date,
       CONVERT(char(10), m.adDateDue, 23) AS due_date,
       CASE WHEN m.acCurrency = 'KM' THEN 'BAM' ELSE m.acCurrency END AS currency,
       m.anFXRate AS fx_rate,
       CAST(m.anForPay - m.anVAT AS decimal(19, 4)) AS net_amount,
       CAST(m.anVAT AS decimal(19, 4)) AS tax_amount,
       CAST(m.anForPay AS decimal(19, 4)) AS gross_amount,
       CASE WHEN m.anForPay = 0 THEN 1 ELSE 0 END AS cancelled,
       (SELECT TOP (1) CAST(o.anQId AS varchar(20)) FROM dbo.tHE_LinkMoveMove l JOIN dbo.tHE_Move o ON o.acKey = l.acKey
         WHERE l.acLnkKey = m.acKey AND l.acType = 'MS' ORDER BY o.anQId) AS related_source_id,
       RTRIM(m.acDocType) AS document_type,
       NULLIF(m.acPayMethod, '') AS payment_method,
       COALESCE(m.adTimeChg, m.adTimeIns) AS modified_at
FROM dbo.tHE_Move m
WHERE m.acDocType IN ('3000', '3020', '3040', '3051', '3400', '3600')
  AND (m.acVerifyStatus = 'P' OR m.acDocType IN ('3040', '3051', '3600'))
  AND m.adDateInv >= '20260101'
  AND COALESCE(m.adTimeChg, m.adTimeIns) IS NOT NULL;
GO
-- Provjera: samo brojevi, bez imena i iznosa
SET NOCOUNT ON;
SELECT 1 AS rb, 'partneri' AS provjera, CAST(COUNT(*) AS int) AS broj,
       CONCAT('JIB 13 cifara=', SUM(CASE WHEN LEN(tax_id) = 13 AND tax_id NOT LIKE '%[^0-9]%' THEN 1 ELSE 0 END), '; JIB drugaciji=', SUM(CASE WHEN LEN(tax_id) <> 13 OR tax_id LIKE '%[^0-9]%' THEN 1 ELSE 0 END),
              '; bez JIB=', SUM(CASE WHEN tax_id IS NULL THEN 1 ELSE 0 END), '; PDV 12 cifara=', SUM(CASE WHEN LEN(vat_id) = 12 AND vat_id NOT LIKE '%[^0-9]%' THEN 1 ELSE 0 END),
              '; PDV 13 cifara=', SUM(CASE WHEN LEN(vat_id) = 13 THEN 1 ELSE 0 END), '; bez drzave=', SUM(CASE WHEN country IS NULL THEN 1 ELSE 0 END), '; razlicitih ID=', COUNT(DISTINCT source_id)) AS detalj
FROM wf.partneri
UNION ALL
SELECT 2, 'isti JIB na vise partnera', COUNT(*), CONCAT('najvise partnera s istim JIB=', MAX(n))
FROM (SELECT COUNT(*) AS n FROM wf.partneri WHERE tax_id IS NOT NULL GROUP BY tax_id HAVING COUNT(*) > 1) x
UNION ALL
SELECT 3, 'isti naziv na vise partnera', COUNT(*), CONCAT('najvise=', MAX(n))
FROM (SELECT COUNT(*) AS n FROM wf.partneri GROUP BY name HAVING COUNT(*) > 1) x
UNION ALL
SELECT 4, CONCAT('fakture ', f.document_type), COUNT(*),
       CONCAT('prvi broj=', MIN(f.number), '; zadnji broj=', MAX(f.number), '; od=', MIN(f.issue_date), '; do=', MAX(f.issue_date), '; razlicitih ID=', COUNT(DISTINCT f.source_id), '; razlicitih brojeva=', COUNT(DISTINCT f.number),
              '; bez partnera=', SUM(CASE WHEN p.source_id IS NULL THEN 1 ELSE 0 END), '; partner bez JIB=', SUM(CASE WHEN p.source_id IS NOT NULL AND p.tax_id IS NULL THEN 1 ELSE 0 END),
              '; odobrenja=', SUM(CASE WHEN f.type = 'credit_note' THEN 1 ELSE 0 END), '; vezana na fakturu=', SUM(CASE WHEN f.related_source_id IS NOT NULL THEN 1 ELSE 0 END), '; nula=', SUM(f.cancelled),
              '; PDV 17=', SUM(CASE WHEN f.tax_amount <> 0 AND ABS(f.tax_amount - f.net_amount * 0.17) < 0.05 THEN 1 ELSE 0 END), '; PDV 0=', SUM(CASE WHEN f.tax_amount = 0 THEN 1 ELSE 0 END),
              '; gotovina=', SUM(CASE WHEN f.payment_method = '1' THEN 1 ELSE 0 END), '; rok prije datuma=', SUM(CASE WHEN f.due_date < f.issue_date THEN 1 ELSE 0 END), '; rok isti dan=', SUM(CASE WHEN f.due_date = f.issue_date THEN 1 ELSE 0 END))
FROM wf.izlazne_fakture f LEFT JOIN wf.partneri p ON p.source_id = f.partner_source_id
GROUP BY f.document_type
UNION ALL
SELECT 5, CONCAT('nepotvrdjene od 1.1.2026, vrsta ', m.acDocType), COUNT(*), CONCAT('starije od 7 dana=', SUM(CASE WHEN m.adDateInv < DATEADD(day, -7, GETDATE()) THEN 1 ELSE 0 END))
FROM dbo.tHE_Move m WHERE m.acDocType IN ('3000', '3020', '3400') AND m.acVerifyStatus <> 'P' AND m.adDateInv >= '20260101' GROUP BY m.acDocType
UNION ALL
SELECT 6, CONCAT('nabavka ', m.acDocType, ' ', m.acCurrency), COUNT(*),
       CONCAT('valuta=osnovica ', SUM(CASE WHEN ABS(m.anCurrValue * m.anFXRate - m.anValue) < 0.05 THEN 1 ELSE 0 END), '; valuta=osnovica+ulazni PDV ', SUM(CASE WHEN ABS(m.anCurrValue * m.anFXRate - m.anValue - m.anVATIn) < 0.05 THEN 1 ELSE 0 END),
              '; placanje=osnovica ', SUM(CASE WHEN ABS(m.anForPay - m.anValue) < 0.05 THEN 1 ELSE 0 END), '; placanje=valuta+ulazni PDV ', SUM(CASE WHEN ABS(m.anCurrValue * m.anFXRate + m.anVATIn - m.anForPay) < 0.05 THEN 1 ELSE 0 END),
              '; ima ulazni PDV ', SUM(CASE WHEN m.anVATIn <> 0 THEN 1 ELSE 0 END), '; ima broj fakture dobavljaca ', SUM(CASE WHEN m.acDoc1 <> '' THEN 1 ELSE 0 END))
FROM dbo.tHE_Move m WHERE m.acDocType IN ('1000', '1010', '1200') GROUP BY m.acDocType, m.acCurrency
ORDER BY rb, provjera;
GO
SET NOEXEC OFF;
GO
