/* Samo čitanje: kako kase bilježe gotovinu i kartice (novembar 2026) i blagajnički dokumenti. */
USE WINGSMEDIA;
SET NOCOUNT ON;
SET TRANSACTION ISOLATION LEVEL READ UNCOMMITTED;
DECLARE @r TABLE (rb int IDENTITY(1,1), dio varchar(30), opis nvarchar(200), broj int, iznos money, posljednji date);

INSERT INTO @r (dio, opis, broj, iznos, posljednji)
SELECT '1 racuni', CONCAT(m.acDocType, ' | status ', m.acVerifyStatus, ' | ', m.acIssuer), COUNT(*), SUM(m.anForPay), MAX(m.adDateInv)
FROM dbo.tHE_Move m WHERE m.acDocType LIKE '32%' AND m.adDateInv >= '20261101' AND m.adDateInv < '20261201'
GROUP BY m.acDocType, m.acVerifyStatus, m.acIssuer ORDER BY m.acDocType;

INSERT INTO @r (dio, opis, broj, iznos, posljednji)
SELECT '2 naplata', CONCAT(m.acDocType, ' | ', c.acPayMethod, ' ', p.acName, ' | ', c.acCurrency, ' | povrat ', c.acIsRefund), COUNT(*), SUM(c.anAmount), MAX(m.adDateInv)
FROM dbo.tHE_Move m JOIN dbo.tHE_MoveCash c ON c.acKey = m.acKey LEFT JOIN dbo.tHE_SetPayMet p ON p.acPayMethod = c.acPayMethod
WHERE m.acDocType LIKE '32%' AND m.adDateInv >= '20261101' AND m.adDateInv < '20261201'
GROUP BY m.acDocType, c.acPayMethod, p.acName, c.acCurrency, c.acIsRefund ORDER BY m.acDocType, c.acPayMethod;

INSERT INTO @r (dio, opis, broj, iznos, posljednji)
SELECT '3 racuni bez naplate', CONCAT(m.acDocType, ' | nacin ', m.acPayMethod), COUNT(*), SUM(m.anForPay), MAX(m.adDateInv)
FROM dbo.tHE_Move m WHERE m.acDocType LIKE '32%' AND m.adDateInv >= '20261101' AND m.adDateInv < '20261201'
  AND NOT EXISTS (SELECT 1 FROM dbo.tHE_MoveCash c WHERE c.acKey = m.acKey)
GROUP BY m.acDocType, m.acPayMethod ORDER BY m.acDocType;

INSERT INTO @r (dio, opis, broj, iznos, posljednji)
SELECT '4 blagajna 2026', CONCAT(b.acDocType, ' ', t.acName, ' | tip ', b.acType, ' | ', b.acPayMethod, ' ', p.acName, ' | ', b.acDept), COUNT(*), SUM(b.anValue), MAX(b.adDate)
FROM dbo.tHE_CashReg b LEFT JOIN dbo.tPA_SetDocType t ON t.acDocType = b.acDocType LEFT JOIN dbo.tHE_SetPayMet p ON p.acPayMethod = b.acPayMethod
WHERE b.adDate >= '20260101'
GROUP BY b.acDocType, t.acName, b.acType, b.acPayMethod, p.acName, b.acDept ORDER BY b.acDocType;

INSERT INTO @r (dio, opis) SELECT '5 nacini placanja', CONCAT(acPayMethod, ' ', acName) FROM dbo.tHE_SetPayMet;
SELECT dio, opis, broj, iznos, posljednji FROM @r ORDER BY rb;
