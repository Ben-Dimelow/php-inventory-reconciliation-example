<?php

declare(strict_types=1);

final readonly class InventoryEvent
{
    public function __construct(
        public string $id,
        public string $sku,
        public int $revision,
        public int $quantity,
    ) {}

    public static function fromPayload(mixed $payload): self
    {
        if (! is_array($payload) || count($payload) !== 4) {
            throw new InvalidArgumentException('Expected four event fields.');
        }

        $id = $payload['id'] ?? null;
        $sku = $payload['sku'] ?? null;
        $revision = $payload['revision'] ?? null;
        $quantity = $payload['quantity'] ?? null;

        if (! is_string($id) || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) !== 1) {
            throw new InvalidArgumentException('Invalid event identifier.');
        }

        if (! is_string($sku) || preg_match('/^[A-Z0-9_-]{1,40}$/D', $sku) !== 1) {
            throw new InvalidArgumentException('Invalid SKU.');
        }

        if (! is_int($revision) || $revision < 1 || ! is_int($quantity) || $quantity < 0) {
            throw new InvalidArgumentException('Invalid revision or quantity.');
        }

        return new self($id, $sku, $revision, $quantity);
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode(
            [$this->id, $this->sku, $this->revision, $this->quantity],
            JSON_THROW_ON_ERROR,
        ));
    }
}

enum ImportOutcome: string
{
    case Applied = 'applied';
    case Duplicate = 'duplicate';
    case Stale = 'stale';
}

final readonly class InventoryImporter
{
    public function __construct(private PDO $database) {}

    public function initializeSchema(): void
    {
        $this->database->exec(
            'CREATE TABLE IF NOT EXISTS inventory (
                sku TEXT PRIMARY KEY,
                revision INTEGER NOT NULL CHECK (revision > 0),
                quantity INTEGER NOT NULL CHECK (quantity >= 0)
            )',
        );
        $this->database->exec(
            'CREATE TABLE IF NOT EXISTS event_receipts (
                id TEXT PRIMARY KEY,
                fingerprint TEXT NOT NULL
            )',
        );
    }

    /** @return array{applied: int, duplicate: int, stale: int} */
    public function import(string $json): array
    {
        $payloads = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        if (! str_starts_with(ltrim($json), '[') || ! is_array($payloads) || ! array_is_list($payloads) || count($payloads) > 1000) {
            throw new InvalidArgumentException('Expected an event list of at most 1000 items.');
        }

        $events = array_map(InventoryEvent::fromPayload(...), $payloads);
        $counts = ['applied' => 0, 'duplicate' => 0, 'stale' => 0];

        $this->database->beginTransaction();
        try {
            foreach ($events as $event) {
                $outcome = $this->apply($event);
                $counts[$outcome->value]++;
            }
            $this->database->commit();
        } catch (Throwable $error) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $error;
        }

        return $counts;
    }

    private function apply(InventoryEvent $event): ImportOutcome
    {
        $receipt = $this->database->prepare('SELECT fingerprint FROM event_receipts WHERE id = ?');
        $receipt->execute([$event->id]);
        $fingerprint = $receipt->fetchColumn();

        if ($fingerprint !== false) {
            if ($fingerprint !== $event->fingerprint()) {
                throw new DomainException('Event identifier reused with different content.');
            }

            return ImportOutcome::Duplicate;
        }

        $current = $this->database->prepare('SELECT revision, quantity FROM inventory WHERE sku = ?');
        $current->execute([$event->sku]);
        $state = $current->fetch(PDO::FETCH_ASSOC);
        $outcome = ImportOutcome::Applied;

        if (is_array($state) && (! is_int($state['revision'] ?? null) || ! is_int($state['quantity'] ?? null))) {
            throw new UnexpectedValueException('Database returned invalid inventory state.');
        }

        if (is_array($state) && $state['revision'] >= $event->revision) {
            if ($state['revision'] === $event->revision && $state['quantity'] !== $event->quantity) {
                throw new DomainException('Conflicting quantities for the same SKU revision.');
            }
            $outcome = ImportOutcome::Stale;
        } else {
            $update = $this->database->prepare(
                'INSERT INTO inventory (sku, revision, quantity) VALUES (?, ?, ?)
                 ON CONFLICT(sku) DO UPDATE SET revision = excluded.revision, quantity = excluded.quantity
                 WHERE excluded.revision > inventory.revision',
            );
            $update->execute([$event->sku, $event->revision, $event->quantity]);
        }

        $insert = $this->database->prepare('INSERT INTO event_receipts (id, fingerprint) VALUES (?, ?)');
        $insert->execute([$event->id, $event->fingerprint()]);

        return $outcome;
    }
}
