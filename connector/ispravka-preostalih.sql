/*
  Ispravka preostale 53 fakture: gotovina (1) u virmansko (2), prava baza. Pokreće Miloš, ručno, jednom.
  Faktura po faktura (isti put kao provjerena 26-3000-001614), sve ili ništa. Rezultat je spisak brojeva: sačuvati ga za eventualno vraćanje.
*/
USE WINGSMEDIA;
SET NOCOUNT ON;
SET XACT_ABORT ON;
DECLARE @f TABLE (acKey char(13) PRIMARY KEY, broj varchar(30), iznos money, pdv money);
DECLARE @k char(13), @ispravno int;
BEGIN TRANSACTION;
INSERT INTO @f
SELECT m.acKey, COALESCE(NULLIF(LTRIM(RTRIM(m.acKeyView)), ''), CONCAT(LEFT(m.acKey, 2), '-', SUBSTRING(m.acKey, 3, 4), '-', RIGHT(m.acKey, 6))), m.anForPay, m.anVAT
FROM dbo.tHE_Move m
WHERE m.acDocType = '3000' AND m.acVerifyStatus = 'P' AND m.adDateInv >= '20260101' AND m.adDateInv < '20270101' AND m.acPayMethod = '1';
IF (SELECT COUNT(*) FROM @f) <> 53
BEGIN
    ROLLBACK TRANSACTION;
    SELECT CONCAT('Nista nije promijenjeno: ocekivane su 53 fakture, a nadjeno je ', (SELECT COUNT(*) FROM @f), '.') AS rezultat;
END
ELSE
BEGIN
    SELECT @k = MIN(acKey) FROM @f;
    WHILE @k IS NOT NULL
    BEGIN
        UPDATE dbo.tHE_Move SET acPayMethod = '2' WHERE acKey = @k AND acPayMethod = '1';
        SELECT @k = MIN(acKey) FROM @f WHERE acKey > @k;
    END;
    SELECT @ispravno = COUNT(*) FROM @f f JOIN dbo.tHE_Move m ON m.acKey = f.acKey AND m.acPayMethod = '2' AND m.anForPay = f.iznos AND m.anVAT = f.pdv;
    IF @ispravno = 53
    BEGIN
        COMMIT TRANSACTION;
        SELECT 'Promijenjene 53 fakture, iznosi i PDV isti.' AS rezultat UNION ALL SELECT broj FROM @f;
    END
    ELSE
    BEGIN
        ROLLBACK TRANSACTION;
        SELECT CONCAT('Nista nije promijenjeno: provjera je prosla za ', @ispravno, ' od 53.') AS rezultat;
    END
END
