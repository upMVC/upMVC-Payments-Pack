<?php

namespace BitsHost\UpmvcPayments;

use App\Etc\Database;
use PDO;

/**
 * Thin persistence for payment_intents (tenant-scoped).
 * Domain apps decide *when* and *why* to charge; this pack stores the attempt.
 */
final class PaymentRecord
{
    /**
     * @param array{
     *   tenant_id:int,
     *   amount_cents:int,
     *   currency:string,
     *   driver:string,
     *   status:string,
     *   provider_ref:?string,
     *   idempotency_key?:?string,
     *   description?:?string,
     *   metadata?:?array<string, mixed>
     * } $row
     */
    public static function create(array $row): int
    {
        $pdo = (new Database())->getConnection();
        $meta = isset($row['metadata']) ? json_encode($row['metadata'], JSON_UNESCAPED_UNICODE) : null;
        $idem = isset($row['idempotency_key']) && trim((string) $row['idempotency_key']) !== ''
            ? substr(trim((string) $row['idempotency_key']), 0, 128)
            : null;

        if ($idem !== null) {
            $stmt = $pdo->prepare(
                'INSERT INTO payment_intents
                 (tenant_id, amount_cents, currency, driver, status, provider_ref, idempotency_key, description, metadata_json, created_at, updated_at)
                 VALUES
                 (:tid, :amt, :cur, :drv, :st, :pref, :idem, :descr, :meta, NOW(), NOW())'
            );
            $stmt->execute([
                ':tid'   => (int) $row['tenant_id'],
                ':amt'   => (int) $row['amount_cents'],
                ':cur'   => strtoupper((string) $row['currency']),
                ':drv'   => (string) $row['driver'],
                ':st'    => (string) $row['status'],
                ':pref'  => $row['provider_ref'] ?? null,
                ':idem'  => $idem,
                ':descr' => $row['description'] ?? null,
                ':meta'  => $meta,
            ]);
            return (int) $pdo->lastInsertId();
        }

        $stmt = $pdo->prepare(
            'INSERT INTO payment_intents
             (tenant_id, amount_cents, currency, driver, status, provider_ref, description, metadata_json, created_at, updated_at)
             VALUES
             (:tid, :amt, :cur, :drv, :st, :pref, :descr, :meta, NOW(), NOW())'
        );
        $stmt->execute([
            ':tid'   => (int) $row['tenant_id'],
            ':amt'   => (int) $row['amount_cents'],
            ':cur'   => strtoupper((string) $row['currency']),
            ':drv'   => (string) $row['driver'],
            ':st'    => (string) $row['status'],
            ':pref'  => $row['provider_ref'] ?? null,
            ':descr' => $row['description'] ?? null,
            ':meta'  => $meta,
        ]);
        return (int) $pdo->lastInsertId();
    }

    /** @return array<string, mixed>|null */
    public static function find(int $id): ?array
    {
        $pdo = (new Database())->getConnection();
        $stmt = $pdo->prepare(
            'SELECT * FROM payment_intents WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    public static function findForTenant(int $tenantId, int $id): ?array
    {
        $pdo = (new Database())->getConnection();
        $stmt = $pdo->prepare(
            'SELECT * FROM payment_intents WHERE id = :id AND tenant_id = :tid LIMIT 1'
        );
        $stmt->execute([':id' => $id, ':tid' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    public static function findByIdempotencyKey(int $tenantId, string $key): ?array
    {
        $clean = substr(trim($key), 0, 128);
        if ($clean === '') {
            return null;
        }
        $pdo = (new Database())->getConnection();
        $stmt = $pdo->prepare(
            'SELECT * FROM payment_intents WHERE tenant_id = :tid AND idempotency_key = :idem LIMIT 1'
        );
        $stmt->execute([':tid' => $tenantId, ':idem' => $clean]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    public static function findByProviderRef(string $driver, string $providerRef): ?array
    {
        $pdo = (new Database())->getConnection();
        $stmt = $pdo->prepare(
            'SELECT * FROM payment_intents WHERE driver = :drv AND provider_ref = :pref LIMIT 1'
        );
        $stmt->execute([':drv' => $driver, ':pref' => $providerRef]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public static function updateStatus(int $tenantId, int $id, string $status, ?string $providerRef = null): bool
    {
        $pdo = (new Database())->getConnection();
        $stmt = $pdo->prepare(
            'UPDATE payment_intents
             SET status = :st,
                 provider_ref = COALESCE(:pref, provider_ref),
                 updated_at = NOW()
             WHERE id = :id AND tenant_id = :tid'
        );
        $stmt->execute([
            ':st'   => $status,
            ':pref' => $providerRef,
            ':id'   => $id,
            ':tid'  => $tenantId,
        ]);
        return $stmt->rowCount() > 0;
    }

    public static function recordRefund(int $tenantId, int $id, int $refundedCents, string $status = 'refunded'): bool
    {
        $pdo = (new Database())->getConnection();
        $stmt = $pdo->prepare(
            'UPDATE payment_intents
             SET refunded_cents = LEAST(amount_cents, refunded_cents + :rc),
                 status = :st,
                 updated_at = NOW()
             WHERE id = :id AND tenant_id = :tid'
        );
        $stmt->execute([
            ':rc'  => max(0, $refundedCents),
            ':st'  => $status,
            ':id'  => $id,
            ':tid' => $tenantId,
        ]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Atomically record an inbound webhook event for replay protection.
     * Returns true if this is the first time the event is seen; false if duplicate.
     */
    public static function claimWebhookEvent(
        string  $driver,
        string  $eventId,
        ?string $providerRef,
        string  $eventType,
        ?string $status
    ): bool {
        $pdo = (new Database())->getConnection();
        $stmt = $pdo->prepare(
            'INSERT IGNORE INTO payment_webhook_events
             (driver, event_id, provider_ref, event_type, status, received_at)
             VALUES (:drv, :eid, :pref, :etype, :st, NOW())'
        );
        $stmt->execute([
            ':drv'   => substr($driver, 0, 32),
            ':eid'   => substr($eventId, 0, 191),
            ':pref'  => $providerRef !== null ? substr($providerRef, 0, 191) : null,
            ':etype' => substr($eventType, 0, 128),
            ':st'    => $status !== null ? substr($status, 0, 32) : null,
        ]);
        return $stmt->rowCount() > 0;
    }
}
