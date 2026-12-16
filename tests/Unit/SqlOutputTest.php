<?php

declare(strict_types=1);

use App\Services\Database\SqlAnswer;
use App\Services\Database\SqlDangers;
use App\Services\Database\SqlOutput;
use App\Services\Database\SqlResult;

function psqlPrinted(string $text): string
{
    return strtr($text, ['{t}' => 'tKEY', '{r}' => 'rKEY', '{f}' => 'fKEY', '{n}' => 'nKEY']);
}

function mysqlRows(string $statement, string $rows): string
{
    return "--------------\n{$statement}\n--------------\n\n<?xml version=\"1.0\"?>\n\n<resultset statement=\"{$statement}\" xmlns:xsi=\"http://www.w3.org/2001/XMLSchema-instance\">{$rows}</resultset>\n";
}

test('what psql prints becomes rows, with NULL apart from empty, line breaks kept and each statement timed', function () {
    [$results, $cut] = SqlOutput::postgres(psqlPrinted("Timing is on.\nCREATE TABLE\nTime: 5.472 ms\n{t}{r}id{r}1{r}2{r}(2 rows)\nINSERT 0 2\nTime: 1.771 ms\n{t}{r}id{f}name{f}ok{r}1{f}a{f}t{r}2{f}{n}{f}f{r}3{f}{f}{n}{r}4{f}two\nlines\nTime: 1.0 ms{f}{n}{r}(4 rows)\nTime: 0.434 ms\nUPDATE 4\nTime: 0.111 ms\n{t}{r}?column?{r}(0 rows)\nTime: 0.129 ms\n{t}{r}{r}(1 row)\nTime: 0.119 ms\nDO\nTime: 2.528 ms\n1\ta\n2\t\\N\nTime: 0.097 ms\n"), 'KEY', 200);

    expect($cut)->toBeFalse()->and($results)->toEqual([
        new SqlResult(verb: 'CREATE TABLE', ms: 5.472),
        new SqlResult(['id'], [['1'], ['2']], false, 'INSERT', 2, 1.771),
        new SqlResult(['id', 'name', 'ok'], [['1', 'a', 't'], ['2', null, 'f'], ['3', '', null], ['4', "two\nlines\nTime: 1.0 ms", null]], false, null, null, 0.434),
        new SqlResult(verb: 'UPDATE', affected: 4, ms: 0.111),
        new SqlResult(['?column?'], [], false, null, null, 0.129),
        new SqlResult([], [], false, null, null, 0.119),
        new SqlResult(verb: 'DO', ms: 2.528),
        new SqlResult(['copy'], [["1\ta"], ["2\t\\N"]], false, 'COPY', null, 0.097),
    ]);
});

test('a psql result longer than the page shows says there is more, and one cut off part way keeps its whole rows', function () {
    [$long] = SqlOutput::postgres(psqlPrinted("Timing is on.\n{t}{r}n{r}1{r}2{r}3{r}(3 rows)\nTime: 0.4 ms\n"), 'KEY', 2);
    [$short, $cut] = SqlOutput::postgres(psqlPrinted("Timing is on.\n{t}{r}n{f}x{r}1{f}aaa{r}2{f}bb"), 'KEY', 200);

    expect($long[0]->rows)->toBe([['1'], ['2']])->and($long[0]->more)->toBeTrue()
        ->and($cut)->toBeTrue()
        ->and($short)->toEqual([new SqlResult(['n', 'x'], [['1', 'aaa']])]);
});

test("psql's errors keep the database's words and point at the same place, without psql's own prefixes", function (string $said, ?string $error, ?string $notices) {
    expect(SqlOutput::postgresSays($said))->toBe([$error, $notices]);
})->with([
    'a column that is not there' => ["psql:<stdin>:1: ERROR:  column \"nope\" does not exist\nLINE 2: SELECT nope FROM t;\n               ^\nHINT:  Perhaps you meant to reference the column \"t.name\".\n", "column \"nope\" does not exist\nSELECT nope FROM t;\n       ^\nHint: Perhaps you meant to reference the column \"t.name\".", null],
    'a notice' => ["psql:<stdin>:4: NOTICE:  hello\n", null, 'hello'],
    'a notice, then an error with detail' => ["psql:<stdin>:1: NOTICE:  one\npsql:<stdin>:2: ERROR:  permission denied to COPY from a file\nDETAIL:  Only some roles.\n", "permission denied to COPY from a file\nDetail: Only some roles.", 'one'],
    'a command' => ["psql:<stdin>:1: error: backslash commands are restricted; only \\unrestrict is allowed\n", 'backslash commands are restricted; only \unrestrict is allowed', null],
    'no memory for it' => ["psql:<stdin>:1: out of memory for query result\n", 'out of memory for query result', null],
    'a refused sign-in' => ["psql: error: connection to server at \"127.0.0.1\", port 5432 failed: FATAL:  password authentication failed for user \"shop\"\n", 'connection to server at "127.0.0.1", port 5432 failed: FATAL:  password authentication failed for user "shop"', null],
    'nothing' => ['', null, null],
]);

test('what mysql prints becomes rows, with NULL apart from empty and markup read back', function () {
    $text = "--------------\nSET SESSION sql_select_limit = 201\n--------------\n\nQuery OK, 0 rows affected (0.00 sec)\n\n--------------\nINSERT INTO t VALUES ('a')\n--------------\n\nQuery OK, 4 rows affected (0.01 sec)\nRecords: 4  Duplicates: 0  Warnings: 0\n\n"
        . mysqlRows('SELECT * FROM t', "\n  <row>\n\t<field name=\"id\">1</field>\n\t<field name=\"a &amp; b\">{&quot;a&quot;: &quot;&lt;b&gt;&quot;}</field>\n\t<field name=\"none\" xsi:nil=\"true\" />\n  </row>\n\n  <row>\n\t<field name=\"id\">2</field>\n\t<field name=\"a &amp; b\">two\nlines\n--------------\nDROP TABLE t\n--------------\n\n&amp;lt;</field>\n\t<field name=\"none\"></field>\n  </row>\n") . "2 rows in set (0.00 sec)\n\n"
        . mysqlRows('SELECT 1 WHERE false', '') . "0 rows in set (1.25 sec)\n\n--------------\n/* tidy */ update t SET a = 1\n--------------\n\nQuery OK, 1 row affected (0.004 sec)\nRows matched: 4  Changed: 1  Warnings: 0\n\nBye\n";
    [$results, $cut] = SqlOutput::mysql($text, 200, skip: 1);

    expect($cut)->toBeFalse()->and($results)->toEqual([
        new SqlResult(null, [], false, 'INSERT', 4, 10.0),
        new SqlResult(['id', 'a & b', 'none'], [['1', '{"a": "<b>"}', null], ['2', "two\nlines\n--------------\nDROP TABLE t\n--------------\n\n&lt;", '']], false, 'SELECT', null, 0.0),
        new SqlResult([], [], false, 'SELECT', null, 1250.0),
        new SqlResult(null, [], false, 'UPDATE', 1, 4.0),
    ]);
});

test('a mysql result longer than the page shows says there is more, and one cut off part way keeps its whole rows', function () {
    $row = fn(int $n): string => "\n  <row>\n\t<field name=\"n\">{$n}</field>\n  </row>\n";
    [$long] = SqlOutput::mysql(mysqlRows('SELECT n FROM t', $row(1) . $row(2) . $row(3)) . "3 rows in set (0.00 sec)\n\nBye\n", 2);
    [$short, $cut] = SqlOutput::mysql(substr(mysqlRows('SELECT n FROM t', $row(1) . $row(2) . "\n  <row>\n\t<field name=\"n\">33"), 0, -strlen("</resultset>\n")), 200);

    expect($long[0]->rows)->toBe([['1'], ['2']])->and($long[0]->more)->toBeTrue()
        ->and($cut)->toBeTrue()->and($short[0]->rows)->toBe([['1'], ['2']]);
});

test("mysql's errors keep the database's words and number", function (string $said, ?string $error) {
    expect(SqlOutput::mysqlSays($said))->toBe($error);
})->with([
    ["ERROR 1054 (42S22) at line 2: Unknown column 'nope' in 'field list'\n", "Unknown column 'nope' in 'field list' (error 1054)"],
    ["mysql: Deprecated program name. Use '/usr/bin/mariadb' instead\nERROR 1792 (25006) at line 2: Cannot execute statement in a READ ONLY transaction\n", 'Cannot execute statement in a READ ONLY transaction (error 1792)'],
    ["ERROR at line 2: Unknown command '\\!'.\n", "Unknown command '\\!'."],
    ["ERROR 1045 (28000): Access denied for user 'shop'@'localhost' (using password: YES)\n", "Access denied for user 'shop'@'localhost' (using password: YES) (error 1045)"],
    ['', null],
]);

test("bytes that aren't text read as hex", function () {
    expect(SqlOutput::readable('héllo'))->toBe('héllo')
        ->and(SqlOutput::readable("\xff\x00"))->toBe('0xff00')
        ->and(SqlOutput::readable(str_repeat("\xff", 1500)))->toBe('0x' . str_repeat('ff', 64) . '... (1,500 bytes)');
});

test('a transaction left open is noticed, and one that ended is not', function (array $verbs, bool $open) {
    expect((new SqlAnswer(array_map(fn(string $verb): SqlResult => new SqlResult(verb: $verb), $verbs)))->leftOpen())->toBe($open);
})->with([
    [['BEGIN', 'UPDATE'], true],
    [['START', 'DELETE'], true],
    [['BEGIN', 'UPDATE', 'COMMIT'], false],
    [['BEGIN', 'ROLLBACK', 'BEGIN', 'UPDATE'], true],
    [['UPDATE'], false],
    [[], false],
]);

test('statements that wipe data are named before they run', function (string $sql, array $dangers) {
    expect(SqlDangers::in($sql))->toBe($dangers);
})->with([
    'a read' => ['SELECT * FROM users', []],
    'some rows' => ['DELETE FROM users WHERE id = 1; UPDATE users SET a = 1 WHERE b = 2', []],
    'every row' => ["delete\nfrom users -- where id = 1\n", ['It deletes every row in users.']],
    'every row changed' => ["UPDATE users u SET name = 'where'", ['It changes every row in users.']],
    'inside a WITH' => ['WITH gone AS (DELETE FROM users RETURNING *) SELECT * FROM gone', ['It deletes every row in users.']],
    'a few at a time' => ['DELETE FROM sessions LIMIT 10', []],
    'tables' => ['DROP TABLE IF EXISTS "billing"."people" CASCADE; TRUNCATE TABLE `orders`; DROP SCHEMA old', ['It drops the table billing.people.', 'It empties orders.', 'It drops the schema old.']],
    'a column' => ['ALTER TABLE users ADD x int, DROP COLUMN email', ['It drops the column email of users.']],
    'a constraint' => ['ALTER TABLE users DROP CONSTRAINT users_email_key; ALTER TABLE users ALTER COLUMN x DROP NOT NULL', []],
    'only words in text' => ["INSERT INTO notes VALUES ('DROP TABLE users; DELETE FROM users'); /* DROP TABLE x */ SELECT 1; DO \$\$ BEGIN DELETE FROM users; END \$\$", []],
]);
