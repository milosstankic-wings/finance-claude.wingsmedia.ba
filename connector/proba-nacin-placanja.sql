/*
  Proba: šta bi promjena načina plaćanja (gotovina u virmansko) na jednoj fakturi promijenila u bazi.
  Prava baza se samo čita. Izmjena se radi na WINGSMEDIA_TEST i na kraju se poništava (ROLLBACK).
*/
USE WINGSMEDIA_TEST;
SET NOCOUNT ON;
SET XACT_ABORT OFF;
DECLARE @r TABLE (rb int IDENTITY(1,1), provjera varchar(60), rezultat nvarchar(400));

-- Prava baza, samo čitanje: šta je vezano za fakture 3000 s gotovinom iz 2026.
INSERT INTO @r (provjera, rezultat)
SELECT 'prava baza: gotovinske fakture', CONCAT('ukupno=', COUNT(*), '; red u naplati=', SUM(x.naplata), '; red u blagajni=', SUM(x.blagajna), '; fiskalni zapis=', SUM(x.fiskal), '; proknjizeno=', SUM(x.knjizeno))
FROM (SELECT CASE WHEN EXISTS (SELECT 1 FROM WINGSMEDIA.dbo.tHE_MoveCash c WITH (NOLOCK) WHERE c.acKey = m.acKey) THEN 1 ELSE 0 END AS naplata,
             CASE WHEN EXISTS (SELECT 1 FROM WINGSMEDIA.dbo.tHE_CashRegItem b WITH (NOLOCK) WHERE b.acLnkKey = m.acKey) THEN 1 ELSE 0 END AS blagajna,
             CASE WHEN EXISTS (SELECT 1 FROM WINGSMEDIA.dbo.tHE_MoveFiscalisation f WITH (NOLOCK) WHERE f.acKey = m.acKey) THEN 1 ELSE 0 END AS fiskal,
             CASE WHEN m.acPosted = 'T' THEN 1 ELSE 0 END AS knjizeno
      FROM WINGSMEDIA.dbo.tHE_Move m WITH (NOLOCK)
      WHERE m.acDocType = '3000' AND m.acVerifyStatus = 'P' AND m.adDateInv >= '20260101' AND m.acPayMethod = '1') x;

INSERT INTO @r (provjera, rezultat)
SELECT 'okidac na tHE_Move', CONCAT(t.name, CASE WHEN t.is_disabled = 1 THEN ' (iskljucen)' ELSE '' END)
FROM sys.triggers t WHERE t.parent_id = OBJECT_ID('dbo.tHE_Move');

-- Probna baza: posljednja potvrđena gotovinska faktura
DECLARE @k char(13), @pre xml, @posle xml;
SELECT TOP (1) @k = m.acKey FROM dbo.tHE_Move m WHERE m.acDocType = '3000' AND m.acVerifyStatus = 'P' AND m.acPayMethod = '1' ORDER BY m.adDateInv DESC, m.acKey DESC;
INSERT INTO @r (provjera, rezultat) VALUES ('probna baza: faktura', COALESCE(@k, 'nema nijedne gotovinske fakture'));

IF @k IS NOT NULL
BEGIN
    DECLARE @veze TABLE (kad char(5), tabela varchar(30), redova int, zbir int);
    BEGIN TRY
        BEGIN TRANSACTION;
        SET @pre = (SELECT * FROM dbo.tHE_Move WHERE acKey = @k FOR XML PATH('r'), TYPE);
        INSERT INTO @veze SELECT 'prije', 'tHE_MoveItem', COUNT(*), CHECKSUM_AGG(BINARY_CHECKSUM(*)) FROM dbo.tHE_MoveItem WHERE acKey = @k;
        INSERT INTO @veze SELECT 'prije', 'tHE_MoveCash', COUNT(*), CHECKSUM_AGG(BINARY_CHECKSUM(*)) FROM dbo.tHE_MoveCash WHERE acKey = @k;
        INSERT INTO @veze SELECT 'prije', 'tHE_MoveFiscalisation', COUNT(*), CHECKSUM_AGG(BINARY_CHECKSUM(*)) FROM dbo.tHE_MoveFiscalisation WHERE acKey = @k;
        INSERT INTO @veze SELECT 'prije', 'tHE_CashRegItem', COUNT(*), CHECKSUM_AGG(BINARY_CHECKSUM(*)) FROM dbo.tHE_CashRegItem WHERE acLnkKey = @k;

        UPDATE dbo.tHE_Move SET acPayMethod = '2' WHERE acKey = @k;

        SET @posle = (SELECT * FROM dbo.tHE_Move WHERE acKey = @k FOR XML PATH('r'), TYPE);
        INSERT INTO @veze SELECT 'posle', 'tHE_MoveItem', COUNT(*), CHECKSUM_AGG(BINARY_CHECKSUM(*)) FROM dbo.tHE_MoveItem WHERE acKey = @k;
        INSERT INTO @veze SELECT 'posle', 'tHE_MoveCash', COUNT(*), CHECKSUM_AGG(BINARY_CHECKSUM(*)) FROM dbo.tHE_MoveCash WHERE acKey = @k;
        INSERT INTO @veze SELECT 'posle', 'tHE_MoveFiscalisation', COUNT(*), CHECKSUM_AGG(BINARY_CHECKSUM(*)) FROM dbo.tHE_MoveFiscalisation WHERE acKey = @k;
        INSERT INTO @veze SELECT 'posle', 'tHE_CashRegItem', COUNT(*), CHECKSUM_AGG(BINARY_CHECKSUM(*)) FROM dbo.tHE_CashRegItem WHERE acLnkKey = @k;
        ROLLBACK TRANSACTION;

        INSERT INTO @r (provjera, rezultat)
        SELECT CONCAT('promijenjeno polje ', COALESCE(a.polje, b.polje)), CONCAT(ISNULL(a.v, 'prazno'), ' -> ', ISNULL(b.v, 'prazno'))
        FROM (SELECT x.n.value('local-name(.)', 'varchar(60)') AS polje, x.n.value('.', 'nvarchar(150)') AS v FROM @pre.nodes('/r/*') x(n)) a
        FULL JOIN (SELECT x.n.value('local-name(.)', 'varchar(60)') AS polje, x.n.value('.', 'nvarchar(150)') AS v FROM @posle.nodes('/r/*') x(n)) b ON b.polje = a.polje
        WHERE a.v IS NULL OR b.v IS NULL OR a.v <> b.v;

        INSERT INTO @r (provjera, rezultat)
        SELECT CONCAT('vezana tabela ', p.tabela), CONCAT('redova ', p.redova, ' -> ', d.redova, CASE WHEN ISNULL(p.zbir, 0) = ISNULL(d.zbir, 0) THEN '; isto' ELSE '; PROMIJENJENO' END)
        FROM @veze p JOIN @veze d ON d.tabela = p.tabela AND d.kad = 'posle' WHERE p.kad = 'prije';
    END TRY
    BEGIN CATCH
        DECLARE @greska nvarchar(400) = LEFT(ERROR_MESSAGE(), 400);
        IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
        INSERT INTO @r (provjera, rezultat) VALUES ('greska', @greska);
    END CATCH;
    INSERT INTO @r (provjera, rezultat)
    SELECT 'poslije ponistavanja nacin placanja', CONCAT(acPayMethod, CASE WHEN acPayMethod = '1' THEN ' (vraceno)' ELSE ' (NIJE VRACENO)' END) FROM dbo.tHE_Move WHERE acKey = @k;
END
SELECT provjera, rezultat FROM @r ORDER BY rb;
