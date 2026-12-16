/*
  Proba: šta se u bazi promijeni kad faktura 3000 pređe s gotovine (1) na virmansko (2).
  Samo WINGSMEDIA_TEST, i na kraju se sve poništava (ROLLBACK). Probna baza nema gotovinsku fakturu,
  pa se posljednja virmanska unutar iste transakcije prvo prebaci na gotovinu, a mjeri se povratak na virmansko.
*/
USE WINGSMEDIA_TEST;
SET NOCOUNT ON;
DECLARE @r TABLE (rb int IDENTITY(1,1), provjera varchar(80), rezultat nvarchar(max));
DECLARE @veze TABLE (kad char(5), tabela varchar(30), redova int, zbir int);
DECLARE @k char(13), @pre xml, @posle xml, @greska nvarchar(400);

INSERT INTO @r (provjera, rezultat)
SELECT CONCAT('okidac ', t.name), CASE WHEN t.name = '_acFiscStatus' THEN OBJECT_DEFINITION(t.object_id) WHEN OBJECT_DEFINITION(t.object_id) LIKE '%acPayMethod%' THEN 'koristi nacin placanja' ELSE 'ne koristi nacin placanja' END
FROM sys.triggers t WHERE t.parent_id = OBJECT_ID('dbo.tHE_Move') AND t.is_disabled = 0;

SELECT TOP (1) @k = m.acKey FROM dbo.tHE_Move m WHERE m.acDocType = '3000' AND m.acVerifyStatus = 'P' AND m.acPayMethod = '2' ORDER BY m.adDateInv DESC, m.acKey DESC;
INSERT INTO @r (provjera, rezultat) VALUES ('probna faktura', COALESCE(@k, 'nema'));

BEGIN TRY
    BEGIN TRANSACTION;
    UPDATE dbo.tHE_Move SET acPayMethod = '1' WHERE acKey = @k;
    SET @pre = (SELECT * FROM dbo.tHE_Move WHERE acKey = @k FOR XML PATH('r'), TYPE);
    INSERT INTO @veze SELECT 'prije', 'tHE_MoveItem', COUNT(*), CHECKSUM_AGG(BINARY_CHECKSUM(*)) FROM dbo.tHE_MoveItem WHERE acKey = @k;
    INSERT INTO @veze SELECT 'prije', 'tHE_MoveCash', COUNT(*), CHECKSUM_AGG(BINARY_CHECKSUM(*)) FROM dbo.tHE_MoveCash WHERE acKey = @k;
    INSERT INTO @veze SELECT 'prije', 'tHE_MoveFiscalisation', COUNT(*), CHECKSUM_AGG(BINARY_CHECKSUM(*)) FROM dbo.tHE_MoveFiscalisation WHERE acKey = @k;

    UPDATE dbo.tHE_Move SET acPayMethod = '2' WHERE acKey = @k;

    SET @posle = (SELECT * FROM dbo.tHE_Move WHERE acKey = @k FOR XML PATH('r'), TYPE);
    INSERT INTO @veze SELECT 'posle', 'tHE_MoveItem', COUNT(*), CHECKSUM_AGG(BINARY_CHECKSUM(*)) FROM dbo.tHE_MoveItem WHERE acKey = @k;
    INSERT INTO @veze SELECT 'posle', 'tHE_MoveCash', COUNT(*), CHECKSUM_AGG(BINARY_CHECKSUM(*)) FROM dbo.tHE_MoveCash WHERE acKey = @k;
    INSERT INTO @veze SELECT 'posle', 'tHE_MoveFiscalisation', COUNT(*), CHECKSUM_AGG(BINARY_CHECKSUM(*)) FROM dbo.tHE_MoveFiscalisation WHERE acKey = @k;
    ROLLBACK TRANSACTION;
END TRY
BEGIN CATCH
    SET @greska = LEFT(ERROR_MESSAGE(), 400);
    IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
    INSERT INTO @r (provjera, rezultat) VALUES ('greska', @greska);
END CATCH;

INSERT INTO @r (provjera, rezultat)
SELECT CONCAT('promijenjeno polje ', COALESCE(a.polje, b.polje)), CONCAT(ISNULL(a.v, 'prazno'), ' -> ', ISNULL(b.v, 'prazno'))
FROM (SELECT x.n.value('local-name(.)', 'varchar(60)') AS polje, x.n.value('.', 'nvarchar(150)') AS v FROM @pre.nodes('/r/*') x(n)) a
FULL JOIN (SELECT x.n.value('local-name(.)', 'varchar(60)') AS polje, x.n.value('.', 'nvarchar(150)') AS v FROM @posle.nodes('/r/*') x(n)) b ON b.polje = a.polje
WHERE a.v IS NULL OR b.v IS NULL OR a.v <> b.v;

INSERT INTO @r (provjera, rezultat)
SELECT CONCAT('vezana tabela ', p.tabela), CONCAT('redova ', p.redova, ' -> ', d.redova, CASE WHEN ISNULL(p.zbir, 0) = ISNULL(d.zbir, 0) THEN '; isto' ELSE '; PROMIJENJENO' END)
FROM @veze p JOIN @veze d ON d.tabela = p.tabela AND d.kad = 'posle' WHERE p.kad = 'prije';

INSERT INTO @r (provjera, rezultat)
SELECT 'poslije ponistavanja', CASE WHEN acPayMethod = '2' THEN 'vraceno kako je bilo' ELSE 'NIJE VRACENO' END FROM dbo.tHE_Move WHERE acKey = @k;
SELECT provjera, rezultat FROM @r ORDER BY rb;
