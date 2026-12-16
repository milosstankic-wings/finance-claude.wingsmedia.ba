-- Wings Finance: pregled strukture PANTHEON baze. Samo čita, ništa ne mijenja i ne vraća podatke o kupcima ni iznose.
-- SSMS: poveži se na SERVER\DATALAB, otvori ovaj fajl i pritisni F5. Dobiješ 5 rezultata;
-- svaki sačuvaj: desni klik na rezultat → Save Results As → CSV (1a, 1b, 1c, 1d, 1e).
USE WINGSMEDIA;
GO

-- 1a. Sve tabele sa brojem redova
SELECT s.name AS shema, t.name AS tabela, SUM(p.rows) AS redova
FROM sys.tables t
JOIN sys.schemas s ON s.schema_id = t.schema_id
JOIN sys.partitions p ON p.object_id = t.object_id AND p.index_id IN (0,1)
GROUP BY s.name, t.name
ORDER BY redova DESC;

-- 1b. Svi pogledi
SELECT s.name AS shema, v.name AS pogled
FROM sys.views v JOIN sys.schemas s ON s.schema_id = v.schema_id
ORDER BY 1, 2;

-- 1c. Sve kolone (veliki rezultat, to je u redu)
SELECT TABLE_SCHEMA, TABLE_NAME, ORDINAL_POSITION, COLUMN_NAME, DATA_TYPE,
       CHARACTER_MAXIMUM_LENGTH, NUMERIC_PRECISION, NUMERIC_SCALE, IS_NULLABLE
FROM INFORMATION_SCHEMA.COLUMNS
ORDER BY TABLE_SCHEMA, TABLE_NAME, ORDINAL_POSITION;

-- 1d. Strani ključevi (veze među tabelama)
SELECT fk.name AS veza,
       OBJECT_NAME(fk.parent_object_id) AS iz_tabele,
       COL_NAME(fkc.parent_object_id, fkc.parent_column_id) AS iz_kolone,
       OBJECT_NAME(fk.referenced_object_id) AS u_tabelu,
       COL_NAME(fkc.referenced_object_id, fkc.referenced_column_id) AS u_kolonu
FROM sys.foreign_keys fk
JOIN sys.foreign_key_columns fkc ON fkc.constraint_object_id = fk.object_id
ORDER BY 2, 1;

-- 1e. Verzija servera i baze
SELECT @@VERSION AS sql_server, DB_NAME() AS baza, SUSER_SNAME() AS prijavljen;

