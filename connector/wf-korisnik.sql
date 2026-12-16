/*
  Wings Finance, 2. dio: korisnik wings_finance_ro, samo za čitanje pogleda wf. Pokrenuti poslije wf-produkcija.sql.
  Lozinka se upisuje samo u red DECLARE @lozinka (najmanje 16 znakova, bez apostrofa). Ne šalje se nikome.
*/
USE WINGSMEDIA;
SET NOCOUNT ON;
DECLARE @lozinka nvarchar(128) = N'OVDJE';

DECLARE @sql nvarchar(max);
DECLARE @r TABLE (provjera varchar(60), rezultat varchar(100));
IF DB_NAME() <> 'WINGSMEDIA' OR LEN(@lozinka) < 16
    SELECT 'Nista nije uradjeno: lozinka mora imati najmanje 16 znakova.' AS rezultat;
ELSE
BEGIN
    SET @sql = CASE WHEN SUSER_ID('wings_finance_ro') IS NULL THEN N'CREATE' ELSE N'ALTER' END
             + N' LOGIN wings_finance_ro WITH PASSWORD = N''' + REPLACE(@lozinka, N'''', N'''''') + N''', CHECK_POLICY = ON;';
    EXEC (@sql);
    IF SUSER_ID('wings_finance_ro') IS NOT NULL
    BEGIN
        IF USER_ID('wings_finance_ro') IS NULL EXEC ('CREATE USER wings_finance_ro FOR LOGIN wings_finance_ro');
        EXEC ('GRANT SELECT ON SCHEMA::wf TO wings_finance_ro');
        INSERT INTO @r SELECT 'prijava lozinkom na serveru', CASE WHEN SERVERPROPERTY('IsIntegratedSecurityOnly') = 1 THEN 'ISKLJUCENA: javi Claudeu' ELSE 'ukljucena' END;
        EXECUTE AS USER = 'wings_finance_ro';
        INSERT INTO @r SELECT 'partneri', CAST(COUNT(*) AS varchar(20)) FROM wf.partneri;
        INSERT INTO @r SELECT 'izlazne fakture', CAST(COUNT(*) AS varchar(20)) FROM wf.izlazne_fakture;
        INSERT INTO @r SELECT 'moze citati PANTHEON tabele', CASE WHEN HAS_PERMS_BY_NAME('dbo.tHE_Move', 'OBJECT', 'SELECT') = 1 THEN 'DA: javi Claudeu' ELSE 'ne' END;
        INSERT INTO @r SELECT 'moze mijenjati PANTHEON tabele', CASE WHEN HAS_PERMS_BY_NAME('dbo.tHE_Move', 'OBJECT', 'UPDATE') = 1 THEN 'DA: javi Claudeu' ELSE 'ne' END;
        REVERT;
    END
    SELECT * FROM @r;
END
