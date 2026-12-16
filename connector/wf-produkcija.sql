/*
  Wings Finance: veza s pravom bazom WINGSMEDIA. Pokreće administrator baze, jednom; ponovno pokretanje je bezbjedno.
  Pravi šemu wf, dva pogleda i korisnika wings_finance_ro koji može samo čitati ta dva pogleda. PANTHEON tabele i podatke ne mijenja.
  PRIJE POKRETANJA: u sljedećem redu upiši svoju lozinku umjesto UPISI_LOZINKU (najmanje 16 znakova, bez apostrofa). Lozinku ne šalji nikome.
  Uklanjanje: DROP VIEW wf.izlazne_fakture; DROP VIEW wf.partneri; DROP USER wings_finance_ro; DROP SCHEMA wf; DROP LOGIN wings_finance_ro;
*/
USE WINGSMEDIA;
EXEC sp_set_session_context N'wf_lozinka', N'UPISI_LOZINKU';
GO
IF DB_NAME() <> 'WINGSMEDIA' OR CAST(SESSION_CONTEXT(N'wf_lozinka') AS nvarchar(128)) = N'UPISI' + N'_LOZINKU' OR LEN(CAST(SESSION_CONTEXT(N'wf_lozinka') AS nvarchar(128))) < 16
BEGIN
    RAISERROR('Nista nije uradjeno: upisi lozinku od najmanje 16 znakova na pocetku skripte.', 16, 1);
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
-- Korisnik samo za čitanje: pravo SELECT na šemi wf i ništa drugo
DECLARE @p nvarchar(128) = CAST(SESSION_CONTEXT(N'wf_lozinka') AS nvarchar(128)), @sql nvarchar(max);
SET @sql = CASE WHEN SUSER_ID('wings_finance_ro') IS NULL THEN N'CREATE' ELSE N'ALTER' END
         + N' LOGIN wings_finance_ro WITH PASSWORD = N''' + REPLACE(@p, N'''', N'''''') + N''', CHECK_POLICY = ON;';
EXEC (@sql);
EXEC sp_set_session_context N'wf_lozinka', NULL;
IF USER_ID('wings_finance_ro') IS NULL CREATE USER wings_finance_ro FOR LOGIN wings_finance_ro;
GRANT SELECT ON SCHEMA::wf TO wings_finance_ro;
GO
-- Provjera kao taj korisnik: pogledi se čitaju, a PANTHEON tabele ne
SET NOCOUNT ON;
DECLARE @r TABLE (provjera varchar(60), rezultat varchar(100));
INSERT INTO @r SELECT 'prijava lozinkom na serveru', CASE WHEN SERVERPROPERTY('IsIntegratedSecurityOnly') = 1 THEN 'ISKLJUCENA: javi Claudeu' ELSE 'ukljucena' END;
EXECUTE AS USER = 'wings_finance_ro';
INSERT INTO @r SELECT 'partneri', CAST(COUNT(*) AS varchar(20)) FROM wf.partneri;
INSERT INTO @r SELECT 'izlazne fakture', CAST(COUNT(*) AS varchar(20)) FROM wf.izlazne_fakture;
INSERT INTO @r SELECT 'moze citati PANTHEON tabele', CASE WHEN HAS_PERMS_BY_NAME('dbo.tHE_Move', 'OBJECT', 'SELECT') = 1 THEN 'DA: javi Claudeu' ELSE 'ne' END;
INSERT INTO @r SELECT 'moze mijenjati PANTHEON tabele', CASE WHEN HAS_PERMS_BY_NAME('dbo.tHE_Move', 'OBJECT', 'UPDATE') = 1 THEN 'DA: javi Claudeu' ELSE 'ne' END;
REVERT;
SELECT * FROM @r;
GO
SET NOEXEC OFF;
GO
