/* Wings Finance: provjera izlaznih faktura na bazi WINGSMEDIA. Samo čitanje, ništa ne pravi. Isti uslovi kao wf.izlazne_fakture. */
USE WINGSMEDIA;
SET NOCOUNT ON;
SET TRANSACTION ISOLATION LEVEL READ UNCOMMITTED;
WITH f AS (
    SELECT m.anQId, m.acKey, RTRIM(m.acDocType) AS vrsta, m.anReceiverQId, m.anForPay, m.anVAT, m.adDateInv, m.adDateDue, m.acPayMethod,
           COALESCE(NULLIF(LTRIM(RTRIM(m.acKeyView)), ''), CONCAT(LEFT(m.acKey, 2), '-', SUBSTRING(m.acKey, 3, 4), '-', RIGHT(m.acKey, 6))) AS broj,
           CASE WHEN EXISTS (SELECT 1 FROM dbo.tHE_LinkMoveMove l WHERE l.acLnkKey = m.acKey AND l.acType = 'MS') THEN 1 ELSE 0 END AS vezana
    FROM dbo.tHE_Move m
    WHERE m.acDocType IN ('3000', '3020', '3040', '3051', '3400', '3600')
      AND (m.acVerifyStatus = 'P' OR m.acDocType IN ('3040', '3051', '3600'))
      AND m.adDateInv >= '20260101'
), p AS (
    SELECT s.anQId, LTRIM(RTRIM(s.acJIBCode)) AS jib FROM dbo.tHE_SetSubj s
    WHERE s.acSubject <> '' AND ISNULL(s.acWarehouse, 'F') <> 'T' AND ISNULL(s.acDept, 'F') <> 'T'
), d AS (
    SELECT jib FROM p WHERE jib <> '' GROUP BY jib HAVING COUNT(*) > 1
)
SELECT CONCAT('fakture ', f.vrsta) AS provjera, COUNT(*) AS broj,
       CONCAT('prvi broj=', MIN(f.broj), '; zadnji broj=', MAX(f.broj), '; do=', CONVERT(varchar(10), MAX(f.adDateInv), 120), '; razlicitih brojeva=', COUNT(DISTINCT f.broj),
              '; kupaca=', COUNT(DISTINCT f.anReceiverQId), '; bez partnera=', SUM(CASE WHEN p.anQId IS NULL THEN 1 ELSE 0 END),
              '; kupac bez JIB=', SUM(CASE WHEN p.jib IS NULL OR p.jib = '' THEN 1 ELSE 0 END), '; kupac s dvostrukim JIB=', SUM(CASE WHEN d.jib IS NOT NULL THEN 1 ELSE 0 END),
              '; negativnih=', SUM(CASE WHEN f.anForPay < 0 THEN 1 ELSE 0 END), '; nula=', SUM(CASE WHEN f.anForPay = 0 THEN 1 ELSE 0 END), '; vezana na fakturu=', SUM(f.vezana),
              '; PDV 17=', SUM(CASE WHEN f.anVAT <> 0 AND ABS(f.anVAT - (f.anForPay - f.anVAT) * 0.17) < 0.05 THEN 1 ELSE 0 END), '; PDV 0=', SUM(CASE WHEN f.anVAT = 0 THEN 1 ELSE 0 END),
              '; gotovina=', SUM(CASE WHEN f.acPayMethod = '1' THEN 1 ELSE 0 END), '; rok prije datuma=', SUM(CASE WHEN f.adDateDue < f.adDateInv THEN 1 ELSE 0 END), '; rok isti dan=', SUM(CASE WHEN f.adDateDue = f.adDateInv THEN 1 ELSE 0 END)) AS detalj
FROM f LEFT JOIN p ON p.anQId = f.anReceiverQId LEFT JOIN d ON d.jib = p.jib
GROUP BY f.vrsta
ORDER BY provjera;
