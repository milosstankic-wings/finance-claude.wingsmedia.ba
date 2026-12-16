/*
  Ispravka načina plaćanja na JEDNOJ fakturi u pravoj bazi: gotovina (1) u virmansko (2). Pokreće Miloš, ručno. Aplikacija ne piše u PANTHEON.
  Na WINGSMEDIA_TEST provjereno 17.12.2026: mijenjaju se samo acPayMethod i adTimeChg, a vezane tabele ostaju iste.
  Vraćanje: isti upit sa zamijenjenim '1' i '2'.
*/
USE WINGSMEDIA;
SET NOCOUNT ON;
SET XACT_ABORT ON;
DECLARE @broj varchar(30) = 'UPISI_BROJ';
DECLARE @k char(13), @n int, @iznos money, @pdv money;
SELECT @n = COUNT(*), @k = MAX(m.acKey), @iznos = MAX(m.anForPay), @pdv = MAX(m.anVAT) FROM dbo.tHE_Move m
WHERE m.acDocType = '3000' AND m.acVerifyStatus = 'P' AND m.adDateInv >= '20260101' AND m.acPayMethod = '1'
  AND COALESCE(NULLIF(LTRIM(RTRIM(m.acKeyView)), ''), CONCAT(LEFT(m.acKey, 2), '-', SUBSTRING(m.acKey, 3, 4), '-', RIGHT(m.acKey, 6))) = @broj;
IF @n <> 1
    SELECT 'Nista nije promijenjeno: nema tacno jedne gotovinske fakture s tim brojem.' AS rezultat;
ELSE
BEGIN
    BEGIN TRANSACTION;
    UPDATE dbo.tHE_Move SET acPayMethod = '2' WHERE acKey = @k AND acPayMethod = '1';
    IF (SELECT COUNT(*) FROM dbo.tHE_Move WHERE acKey = @k AND acPayMethod = '2' AND anForPay = @iznos AND anVAT = @pdv) = 1
    BEGIN
        COMMIT TRANSACTION;
        SELECT CONCAT('Promijenjena faktura ', @broj, ': gotovina u virmansko, iznos i PDV isti.') AS rezultat;
    END
    ELSE
    BEGIN
        ROLLBACK TRANSACTION;
        SELECT 'Nista nije promijenjeno: provjera poslije izmjene nije prosla.' AS rezultat;
    END
END
