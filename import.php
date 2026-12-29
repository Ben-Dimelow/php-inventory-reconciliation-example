<?php

declare(strict_types=1);

require __DIR__.'/Importer.php';

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php import.php <database.sqlite> <feed.json>\n");
    exit(2);
}

try {
    $feed = file_get_contents($argv[2]);
    if ($feed === false) {
        throw new RuntimeException('Feed file could not be read.');
    }
    $database = new PDO('sqlite:'.$argv[1], null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $importer = new InventoryImporter($database);
    $importer->initializeSchema();
    echo json_encode($importer->import($feed), JSON_THROW_ON_ERROR).PHP_EOL;
} catch (InvalidArgumentException|JsonException|DomainException $error) {
    fwrite(STDERR, 'Rejected batch: '.$error->getMessage().PHP_EOL);
    exit(2);
} catch (Throwable) {
    fwrite(STDERR, "Import failed; inspect file/database access and retry the same batch.\n");
    exit(1);
}
