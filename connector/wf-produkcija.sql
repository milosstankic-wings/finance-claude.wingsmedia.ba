/*
  Wings Finance: veza s pravom bazom WINGSMEDIA, 1. dio: šema wf i dva pogleda. Pokreće administrator baze; ponovno pokretanje je bezbjedno.
  PANTHEON tabele i podatke ne mijenja. Poslije ovoga ide wf-korisnik.sql.
  Uklanjanje: DROP VIEW wf.izlazne_fakture; DROP VIEW wf.partneri; DROP USER wings_finance_ro; DROP SCHEMA wf; DROP LOGIN wings_finance_ro;
*/
USE WINGSMEDIA;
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
       (SELECT LEFT(STRING_AGG(x.broj, ', ') WITHIN GROUP (ORDER BY x.broj), 80) FROM (
            SELECT DISTINCT COALESCE(NULLIF(LTRIM(RTRIM(o.acKeyView)), ''), CONCAT(LEFT(o.acKey, 2), '-', SUBSTRING(o.acKey, 3, 4), '-', RIGHT(o.acKey, 6))) AS broj
            FROM dbo.tHE_MoveItem i JOIN dbo.tHE_LinkMoveItemOrderItem l ON l.anMoveItemQId = i.anQId
            JOIN dbo.tHE_OrderItem oi ON oi.anQId = l.anOrderItemQId JOIN dbo.tHE_Order o ON o.acKey = oi.acKey
            WHERE i.acKey = m.acKey) x) AS order_reference,
       COALESCE(m.adTimeChg, m.adTimeIns) AS modified_at
FROM dbo.tHE_Move m
WHERE m.acDocType IN ('3000', '3020', '3040', '3051', '3400', '3600')
  AND (m.acVerifyStatus = 'P' OR m.acDocType IN ('3040', '3051', '3600'))
  AND m.adDateInv >= '20260101'
  AND COALESCE(m.adTimeChg, m.adTimeIns) IS NOT NULL;
GO
SELECT 'Pogledi su napravljeni.' AS rezultat, (SELECT COUNT(*) FROM wf.partneri) AS partneri, (SELECT COUNT(*) FROM wf.izlazne_fakture) AS fakture;
