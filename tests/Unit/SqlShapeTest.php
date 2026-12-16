<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Services\Database\SqlShape;

function sqlTables(DatabaseType $type, string $sql): array
{
    $tables = SqlShape::of($sql, $type)->tables();
    sort($tables);

    return $tables;
}

test('it names the tables a PostgreSQL statement uses, and nothing else', function (string $sql, array $tables) {
    expect(sqlTables(DatabaseType::Postgresql, $sql))->toBe($tables);
})->with([
    ['SELECT COUNT(*) FROM customers', ['customers']],
    ['SELECT o.total FROM billing."Orders" o JOIN "customers" c ON c.id = o.customer_id', ['customers', 'orders']],
    ['SELECT * FROM customers c, invoices i WHERE c.id = i.customer_id ORDER BY c.id, i.id', ['customers', 'invoices']],
    ['SELECT c.*, (SELECT COUNT(*) FROM orders o WHERE o.customer_id = c.id) FROM ONLY customers c', ['customers', 'orders']],
    ['SELECT * FROM (customers c JOIN orders o ON true), invoices', ['customers', 'invoices', 'orders']],
    ['SELECT * FROM customers c LEFT JOIN LATERAL (SELECT * FROM orders LIMIT 1) o ON true, invoices', ['customers', 'invoices', 'orders']],
    ['SELECT EXTRACT(year FROM created_at), SUBSTRING(lower(email) FROM 1 FOR 3), TRIM(BOTH \' \' FROM name) FROM customers', ['customers']],
    ['SELECT a IS NOT DISTINCT FROM b, a IS DISTINCT FROM c FROM customers', ['customers']],
    ['SELECT * FROM generate_series(1, 10) AS n, LATERAL unnest(ARRAY[n.a, n.b]) u, customers', ['customers']],
    ['SELECT * FROM customers JOIN orders ON orders.id = ANY(ARRAY[customers.a, customers.b])', ['customers', 'orders']],
    ['WITH a AS(SELECT * FROM customers), b (x, y) AS MATERIALIZED (SELECT 1, 2) SELECT * FROM a, b JOIN invoices ON true', ['customers', 'invoices']],
    ['WITH RECURSIVE tree AS (SELECT id FROM customers UNION ALL SELECT c.id FROM customers c JOIN tree ON tree.id = c.parent_id) SELECT * FROM tree', ['customers']],
    ['WITH gone AS (DELETE FROM invoices RETURNING *) INSERT INTO customers SELECT * FROM gone', ['customers', 'invoices']],
    ['SELECT \'from nowhere\', "from" FROM customers -- from nowhere', ['customers']],
    ['SELECT $$ from nowhere $$, E\'it\\\'s from nowhere\' /* from nowhere */ FROM customers', ['customers']],
    ['SELECT * FROM billing."order-lines", "we""ird", commandé', ['commandé', 'order-lines', 'we"ird']],
    ['SELECT relname FROM pg_class JOIN information_schema.tables t ON true', []],
    ['INSERT INTO invoices (total) VALUES (20)', ['invoices']],
    ['INSERT INTO billing.orders (total) SELECT 1 FROM customers', ['customers', 'orders']],
    ['INSERT INTO customers (email) VALUES (\'a\') ON CONFLICT (email) DO UPDATE SET email = EXCLUDED.email', ['customers']],
    ['UPDATE customers c SET total = o.total, seen = now() FROM orders o WHERE o.customer_id = c.id', ['customers', 'orders']],
    ['DELETE FROM customers USING invoices WHERE invoices.customer_id = customers.id', ['customers', 'invoices']],
    ['MERGE INTO customers c USING invoices i ON c.id = i.customer_id WHEN MATCHED THEN UPDATE SET email = i.email', ['customers', 'invoices']],
    ['SELECT * FROM customers FOR NO KEY UPDATE', ['customers']],
    ['EXPLAIN ANALYZE UPDATE customers SET a = 1 FROM orders', ['customers', 'orders']],
    ['TRUNCATE TABLE ONLY invoices, customers CASCADE', ['customers', 'invoices']],
    ['TRUNCATE invoices', ['invoices']],
    ['ALTER TABLE IF EXISTS invoices ADD COLUMN a int, ADD COLUMN b int', ['invoices']],
    ['DROP TABLE IF EXISTS invoices, customers', ['customers', 'invoices']],
    ['CREATE TABLE copies AS SELECT * FROM customers', ['customers']],
    ['CREATE TABLE notes (id int, customer_id int REFERENCES customers ON DELETE CASCADE)', ['customers']],
    ['CREATE VIEW recent AS SELECT * FROM customers c JOIN orders o ON o.customer_id = c.id', ['customers', 'orders']],
    ['CREATE UNIQUE INDEX by_email ON customers USING btree (email, name)', ['customers']],
    ['REFRESH MATERIALIZED VIEW CONCURRENTLY recent', ['recent']],
    ['TABLE customers', ['customers']],
    ['VALUES (1, 2), (3, 4)', []],
]);

test('it reads MySQL its own way', function (string $sql, array $tables) {
    expect(sqlTables(DatabaseType::Mysql, $sql))->toBe($tables);
})->with([
    ['INSERT INTO `shop`.`customers` (email) VALUES (\'a\') ON DUPLICATE KEY UPDATE email = VALUES(email)', ['customers']],
    ['INSERT IGNORE customers SET email = \'a\'', ['customers']],
    ['REPLACE INTO customers (id) VALUES (1)', ['customers']],
    ['UPDATE orders o JOIN customers c ON c.id = o.customer_id SET o.total = 1, c.email = \'x\'', ['customers', 'orders']],
    ['UPDATE orders, customers SET orders.total = 1', ['customers', 'orders']],
    ['DELETE o FROM orders o JOIN customers c ON c.id = o.customer_id', ['customers', 'orders']],
    ['SELECT CONVERT(email USING utf8mb4), REPLACE(email, \'a\', \'b\') FROM customers LIMIT 10, 20', ['customers']],
    ['SELECT \'it\\\'s from nowhere\', "from nowhere" FROM customers # from nowhere', ['customers']],
    ['SELECT 1 FROM DUAL', []],
    ['DESCRIBE customers', ['customers']],
    ['SHOW COLUMNS FROM customers', ['customers']],
    ['RENAME TABLE customers TO people', ['customers']],
]);

test('it tells a change from a read', function (string $sql, bool $changes) {
    expect(SqlShape::of($sql, DatabaseType::Mysql)->changes())->toBe($changes);
})->with([
    ['SELECT * FROM customers', false],
    ['SELECT REPLACE(a, \'x\', \'y\'), `update` FROM customers FOR UPDATE', false],
    ['SELECT \'delete from customers\'', false],
    ['EXPLAIN SELECT * FROM customers', false],
    ['INSERT INTO customers (id) VALUES (1)', true],
    ['REPLACE INTO customers (id) VALUES (1)', true],
    ['TRUNCATE customers', true],
    ['WITH a AS (SELECT 1) SELECT * FROM a', false],
    ['WITH a AS (SELECT 1) UPDATE customers JOIN a SET email = NULL', true],
    ['WITH a AS (SELECT 1) DELETE o FROM orders o', true],
    ['WITH a AS (DELETE FROM orders RETURNING *) SELECT * FROM a', true],
    ['EXPLAIN ANALYZE DELETE FROM orders', true],
]);

test('it wants one statement it knows', function (DatabaseType $type, string $sql, bool $one) {
    expect(SqlShape::of($sql, $type)->isOneStatement())->toBe($one);
})->with([
    [DatabaseType::Postgresql, "-- Every customer\nSELECT 1;", true],
    [DatabaseType::Postgresql, "SELECT ';', \$\$;\$\$, \"a;b\"", true],
    [DatabaseType::Postgresql, 'SELECT 1; DROP TABLE customers', false],
    [DatabaseType::Postgresql, "SELECT 'C:\\'; DROP TABLE customers; --'", false],
    [DatabaseType::Mysql, "SELECT 'C:\\'; DROP TABLE customers; --'", true],
    [DatabaseType::Mysql, 'SELECT 1 /*!50000 INTO OUTFILE "x" */', false],
    [DatabaseType::Mysql, 'SELECT 1 /* a note; really */', true],
    [DatabaseType::Postgresql, 'GRANT ALL ON customers TO someone', false],
    [DatabaseType::Postgresql, 'Here is your query', false],
    [DatabaseType::Postgresql, '', false],
]);

test('it changes the quoted texts of a statement and leaves the rest as it was', function () {
    $sql = "SELECT 'a', \"b\" /* 'c' */ FROM x WHERE y = E'd\\'e' -- 'f'";

    expect(SqlShape::withTexts($sql, DatabaseType::Postgresql, fn(string $text): string => "'?'"))->toBe("SELECT '?', \"b\" /* 'c' */ FROM x WHERE y = '?' -- 'f'");
});
