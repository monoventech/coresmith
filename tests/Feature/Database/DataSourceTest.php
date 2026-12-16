<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DataSource;

test('a database address is read whole, with its password decoded and its usual port', function (DatabaseType $type, string $address, array $read) {
    $source = DataSource::read($type, $address);

    expect([$source->host, $source->port, $source->user, $source->password, $source->name, $source->sslMode, $source->link])->toBe([...$read, null]);
})->with([
    'postgres' => [DatabaseType::Postgresql, 'postgres://shop:p%40ss%2Fw%3Ard@db.example.com:6543/shop_live?sslmode=require&pgbouncer=true', ['db.example.com', 6543, 'shop', 'p@ss/w:rd', 'shop_live', 'require']],
    'postgresql, no port' => [DatabaseType::Postgresql, " postgresql://shop:secret@db.example.com/shop\n", ['db.example.com', 5432, 'shop', 'secret', 'shop', null]],
    'an sslmode nobody knows' => [DatabaseType::Postgresql, 'postgres://shop@db.example.com/shop?sslmode=$(id)', ['db.example.com', 5432, 'shop', '', 'shop', null]],
    'IPv6' => [DatabaseType::Postgresql, 'postgres://shop:secret@[2001:db8::7]/shop', ['2001:db8::7', 5432, 'shop', 'secret', 'shop', null]],
    'mysql' => [DatabaseType::Mysql, 'mysql://shop:secret@db.example.com/shop', ['db.example.com', 3306, 'shop', 'secret', 'shop', null]],
    'mariadb' => [DatabaseType::Mysql, 'mariadb://shop:secret@db.example.com:3307/shop', ['db.example.com', 3307, 'shop', 'secret', 'shop', null]],
]);

test('a link to a dump works for either engine', function (DatabaseType $type) {
    $source = DataSource::read($type, 'https://files.example.com/dumps/shop.sql.gz?X-Amz-Signature=abc');

    expect($source->link)->toBe('https://files.example.com/dumps/shop.sql.gz?X-Amz-Signature=abc')
        ->and($source->host)->toBe('files.example.com');
})->with([DatabaseType::Postgresql, DatabaseType::Mysql]);

test('an address Coresmith cannot use says what to enter', function (DatabaseType $type, string $address, string $message) {
    expect(fn() => DataSource::read($type, $address))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'nothing like an address' => [DatabaseType::Postgresql, 'shop', "Coresmith can't read that address. If its password has characters such as # or /, write them percent-encoded, like %23 or %2F."],
    'a bare slash in the password' => [DatabaseType::Postgresql, 'postgres://shop:pa/ss@db.example.com/shop', "Coresmith can't read that address."],
    'a quote that could end the settings file' => [DatabaseType::Mysql, "https://example.com/a.sql\"\noutput = \"/etc/passwd", "Coresmith can't read that address."],
    'the other engine' => [DatabaseType::Postgresql, 'mysql://shop:secret@db.example.com/shop', 'Start the address with postgres://, or the link to a dump with https://.'],
    'a file on the server' => [DatabaseType::Mysql, 'file://localhost/etc/shadow', 'Start the address with mysql://, or the link to a dump with https://.'],
    "the cloud provider's own services" => [DatabaseType::Postgresql, 'http://169.254.169.254/latest/meta-data', "That address belongs to your cloud provider's internal services, so there's no database there."],
    'the same by name' => [DatabaseType::Mysql, 'https://metadata.google.internal./dump.sql', "That address belongs to your cloud provider's internal services"],
    'the same inside IPv6' => [DatabaseType::Postgresql, 'postgres://a:b@[::ffff:169.254.169.254]/x', "That address belongs to your cloud provider's internal services"],
    'no database' => [DatabaseType::Mysql, 'mysql://shop:secret@db.example.com', "The address needs a user and the database's name, like mysql://user:password@host/name."],
    'a name that reads as an option' => [DatabaseType::Postgresql, 'postgres://shop:secret@db.example.com/--file=x', "The address needs a user and the database's name"],
]);

test('a database is never imported into itself', function (string $address, bool $itself) {
    $server = Server::factory()->make(['ip_address' => '203.0.113.7']);
    $database = ManagedDatabase::factory()->make(['type' => DatabaseType::Postgresql, 'name' => 'shop', 'port' => 5432])->setRelation('server', $server);

    expect(DataSource::read(DatabaseType::Postgresql, $address)->is($database))->toBe($itself);
})->with([
    ['postgres://shop:secret@127.0.0.1/shop', true],
    ['postgres://shop:secret@203.0.113.7:5432/shop', true],
    ['postgres://shop:secret@127.0.0.1/shop_old', false],
    ['postgres://shop:secret@127.0.0.1:5433/shop', false],
    ['postgres://shop:secret@db.example.com/shop', false],
]);
