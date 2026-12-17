/*
  Wings Finance: pogledu wf.izlazne_fakture dodaje broj predračuna iz kojeg je faktura nastala (kolona order_reference).
  Pokreće administrator baze u SSMS-u (F5). Mijenja samo pogled wf.izlazne_fakture; PANTHEON tabele i podatke ne dira.
  Konektor poslije toga sam jednom ponovo pošalje sve fakture iz 2026, sada s brojem predračuna. Ponovno pokretanje je bezbjedno.
  Vraćanje na staro: prethodna verzija pogleda je u istoriji fajla wf-produkcija.sql.
*/
USE WINGSMEDIA;
GO
IF DB_NAME() <> 'WINGSMEDIA' OR OBJECT_ID('wf.izlazne_fakture', 'V') IS NULL
BEGIN
    RAISERROR('Nije prava baza ili pogled wf.izlazne_fakture ne postoji. Nista nije uradjeno.', 16, 1);
    SET NOEXEC ON;
END
GO
DECLARE @od varchar(23) = CONVERT(varchar(23), GETDATE(), 126);
DECLARE @sql nvarchar(max) = N'CREATE OR ALTER VIEW wf.izlazne_fakture AS
SELECT CAST(m.anQId AS varchar(20)) AS source_id,
       COALESCE(NULLIF(LTRIM(RTRIM(m.acKeyView)), ''''), CONCAT(LEFT(m.acKey, 2), ''-'', SUBSTRING(m.acKey, 3, 4), ''-'', RIGHT(m.acKey, 6))) AS number,
       CASE WHEN m.anForPay < 0 THEN ''credit_note'' ELSE ''invoice'' END AS type,
       CAST(m.anReceiverQId AS varchar(20)) AS partner_source_id,
       CONVERT(char(10), m.adDateInv, 23) AS issue_date,
       CONVERT(char(10), m.adDateDue, 23) AS due_date,
       CASE WHEN m.acCurrency = ''KM'' THEN ''BAM'' ELSE m.acCurrency END AS currency,
       m.anFXRate AS fx_rate,
       CAST(m.anForPay - m.anVAT AS decimal(19, 4)) AS net_amount,
       CAST(m.anVAT AS decimal(19, 4)) AS tax_amount,
       CAST(m.anForPay AS decimal(19, 4)) AS gross_amount,
       CASE WHEN m.anForPay = 0 THEN 1 ELSE 0 END AS cancelled,
       (SELECT TOP (1) CAST(o.anQId AS varchar(20)) FROM dbo.tHE_LinkMoveMove l JOIN dbo.tHE_Move o ON o.acKey = l.acKey
         WHERE l.acLnkKey = m.acKey AND l.acType = ''MS'' ORDER BY o.anQId) AS related_source_id,
       RTRIM(m.acDocType) AS document_type,
       NULLIF(m.acPayMethod, '''') AS payment_method,
       (SELECT LEFT(STRING_AGG(x.broj, '', '') WITHIN GROUP (ORDER BY x.broj), 80) FROM (
            SELECT DISTINCT COALESCE(NULLIF(LTRIM(RTRIM(o.acKeyView)), ''''), CONCAT(LEFT(o.acKey, 2), ''-'', SUBSTRING(o.acKey, 3, 4), ''-'', RIGHT(o.acKey, 6))) AS broj
            FROM dbo.tHE_MoveItem i JOIN dbo.tHE_LinkMoveItemOrderItem l ON l.anMoveItemQId = i.anQId
            JOIN dbo.tHE_OrderItem oi ON oi.anQId = l.anOrderItemQId JOIN dbo.tHE_Order o ON o.acKey = oi.acKey
            WHERE i.acKey = m.acKey) x) AS order_reference,
       CASE WHEN COALESCE(m.adTimeChg, m.adTimeIns) < ''{OD}'' THEN CAST(''{OD}'' AS datetime) ELSE COALESCE(m.adTimeChg, m.adTimeIns) END AS modified_at
FROM dbo.tHE_Move m
WHERE m.acDocType IN (''3000'', ''3020'', ''3040'', ''3051'', ''3400'', ''3600'')
  AND (m.acVerifyStatus = ''P'' OR m.acDocType IN (''3040'', ''3051'', ''3600''))
  AND m.adDateInv >= ''20260101''
  AND COALESCE(m.adTimeChg, m.adTimeIns) IS NOT NULL;';
SET @sql = REPLACE(@sql, N'{OD}', @od);
EXEC sys.sp_executesql @sql;
GO
SELECT 'Pogled je dopunjen.' AS rezultat, COUNT(*) AS faktura, SUM(CASE WHEN order_reference IS NOT NULL THEN 1 ELSE 0 END) AS s_brojem_predracuna,
       SUM(CASE WHEN order_reference LIKE '%-0101-%' THEN 1 ELSE 0 END) AS od_toga_0101, MIN(order_reference) AS primjer, MAX(LEN(order_reference)) AS najduzi
FROM wf.izlazne_fakture;
GO
SET NOEXEC OFF;
GO
