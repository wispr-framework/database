<?php

declare(strict_types=1);

/**
 * Identifiers an application can generate itself.
 *
 * A UUID or ULID is only useful if the column, the format and the sort order
 * agree, so each of the three is checked here.
 *
 * Run: php packages/database/tests/ids.php
 */

require __DIR__ . '/bootstrap.php';

use Wispr\Database\Connection;
use Wispr\Database\Ulid;
use Wispr\Database\Uuid;

$harness = new Harness();

echo "uuid v4\n";

$v4 = Uuid::v4();

$harness->ok('the canonical shape', preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $v4) === 1);
$harness->ok('a thousand are all different', count(array_unique(array_map(Uuid::v4(...), range(1, 1000)))) === 1000);

echo "\nuuid v7\n";

$early = Uuid::v7(1_700_000_000_000);
$late = Uuid::v7(1_700_000_001_000);

$harness->ok('version 7 in the right nibble', $early[14] === '7');
$harness->ok('the RFC variant in the right nibble', in_array($early[19], ['8', '9', 'a', 'b'], true));
$harness->ok('a later timestamp sorts after an earlier one', strcmp($early, $late) < 0);
$harness->ok('same millisecond, different values', Uuid::v7(42) !== Uuid::v7(42));
$harness->ok('a timestamp beyond 48 bits is refused', (static function (): bool {
    try {
        Uuid::v7(2 ** 49);

        return false;
    } catch (\InvalidArgumentException) {
        return true;
    }
})());

echo "\nulid\n";

$ulid = Ulid::generate();

$harness->ok('26 characters', strlen($ulid) === 26);
$harness->ok('Crockford base32 only', preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $ulid) === 1);
$harness->ok('the time prefix orders the values', strcmp(Ulid::generate(1_700_000_000_000), Ulid::generate(1_700_000_001_000)) < 0);
$harness->ok('a thousand are all different', count(array_unique(array_map(Ulid::generate(...), range(1, 1000)))) === 1000);

echo "\nthe columns accept them\n";

$db = Connection::sqlite();
$db->schema()->create('events', static function ($table): void {
    $table->uuid('id');
    $table->ulid('stream');
    $table->string('name', 40);
});

$db->table('events')->insert(['id' => Uuid::v7(), 'stream' => Ulid::generate(), 'name' => 'booking.created']);

$row = $db->table('events')->first();

$harness->ok('a uuid round-trips', preg_match('/^[0-9a-f-]{36}$/', (string) ($row['id'] ?? '')) === 1);
$harness->ok('a ulid round-trips', strlen((string) ($row['stream'] ?? '')) === 26);

$sql = (string) $db->pdo()->query("SELECT sql FROM sqlite_master WHERE name = 'events'")->fetchColumn();

$harness->ok('the uuid column is CHAR(36) on sqlite', str_contains($sql, 'CHAR(36)'));
$harness->ok('the ulid column is CHAR(26)', str_contains($sql, 'CHAR(26)'));

exit($harness->report());
