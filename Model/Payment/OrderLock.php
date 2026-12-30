<?php

declare(strict_types=1);

namespace Iyzico\Kolai\Model\Payment;

use Iyzico\Kolai\Model\Db\IsolatedConnection;

/**
 * Per-order mutexes, one per kind of work:
 *  - REFUND: two admins (or a double-clicked button) cannot plan against the same
 *    ledger at once and both refund the same balance. Fails fast, never queues.
 *  - UPDATE: concurrent PATCH /orders/{id} calls run one after the other, so a
 *    "paid" and a "canceled" cannot both act on the same pending order.
 *
 * MySQL named locks are held by the session that took them. Taking it on the
 * isolated connection keeps it independent of the credit memo transaction and
 * of the connection pool Magento may reuse.
 */
class OrderLock
{
    public const REFUND = 'refund';
    public const UPDATE = 'update';

    private IsolatedConnection $db;

    private ?string $database = null;

    public function __construct(IsolatedConnection $db)
    {
        $this->db = $db;
    }

    /** @param int $wait Seconds to queue for the lock; 0 fails at once. */
    public function acquire(int $orderId, string $purpose = self::REFUND, int $wait = 0): bool
    {
        return (string) $this->db->get()->fetchOne(
            'SELECT GET_LOCK(?, ?)',
            [$this->name($orderId, $purpose), $wait]
        ) === '1';
    }

    public function release(int $orderId, string $purpose = self::REFUND): void
    {
        $this->db->get()->fetchOne('SELECT RELEASE_LOCK(?)', [$this->name($orderId, $purpose)]);
    }

    /** Lock names are server-wide, so two stores sharing a MySQL server must not collide. */
    private function name(int $orderId, string $purpose): string
    {
        if ($this->database === null) {
            $this->database = (string) $this->db->get()->fetchOne('SELECT DATABASE()');
        }

        // MySQL caps lock names at 64 characters; hash the database part to fit.
        return 'kolai_' . $purpose . '_' . substr(md5($this->database), 0, 12) . '_' . $orderId;
    }
}
