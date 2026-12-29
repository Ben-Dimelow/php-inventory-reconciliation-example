<?php

declare(strict_types=1);

require __DIR__.'/Importer.php';

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

/** @param class-string<Throwable> $expected */
function rejects(InventoryImporter $importer, string $payload, string $expected): void
{
    try {
        $importer->import($payload);
    } catch (Throwable $error) {
        check($error instanceof $expected, 'Unexpected exception: '.$error::class);

        return;
    }
    throw new RuntimeException('Expected rejection.');
}

$database = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$importer = new InventoryImporter($database);
$importer->initializeSchema();
$feed = file_get_contents(__DIR__.'/fixtures/feed.json');
if ($feed === false) {
    throw new RuntimeException('Fixture missing.');
}
check($importer->import($feed) === ['applied' => 3, 'duplicate' => 0, 'stale' => 1], 'Initial counts');
check($importer->import($feed) === ['applied' => 0, 'duplicate' => 4, 'stale' => 0], 'Replay counts');
rejects($importer, '[{"id":"x","sku":"DEMO","revision":1,"quantity":"3"}]', InvalidArgumentException::class);
rejects($importer, '{', JsonException::class);
rejects($importer, '{}', InvalidArgumentException::class);
rejects($importer, '[{"id":"demo-001","sku":"DEMO-SWITCH","revision":1,"quantity":99}]', DomainException::class);
rejects($importer, '[{"id":"demo-005","sku":"DEMO-SWITCH","revision":2,"quantity":99}]', DomainException::class);
rejects(
    $importer,
    '[{"id":"new","sku":"DEMO-SWITCH","revision":3,"quantity":99},
      {"id":"demo-001","sku":"DEMO-SWITCH","revision":1,"quantity":99}]',
    DomainException::class,
);
$query = $database->query("SELECT quantity FROM inventory WHERE sku = 'DEMO-SWITCH'");
check($query !== false && (int) $query->fetchColumn() === 8, 'Batch rollback preserved quantity');
$query = $database->query("SELECT COUNT(*) FROM event_receipts WHERE id = 'new'");
check($query !== false && (int) $query->fetchColumn() === 0, 'Receipt rolled back');
echo "PASS: initial import, replay, validation, conflicts and atomic rollback.\n";
