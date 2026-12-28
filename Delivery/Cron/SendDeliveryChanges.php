<?php
declare(strict_types=1);

namespace Pushwoosh\Delivery\Cron;

use Magento\Framework\Lock\LockManagerInterface;
use Pushwoosh\Delivery\Model\Mview\DeliveryChanges;

// Sends the table's changes every minute; the lock keeps a slow run and the next one from sending twice.
class SendDeliveryChanges
{
    private const LOCK = 'pushwoosh_delivery_changes';

    // changes per run, so a bulk load of the table is spread over several runs
    private const MAX_CHANGES = 2000;

    /**
     * @var DeliveryChanges
     */
    private $changes;

    /**
     * @var LockManagerInterface
     */
    private $lockManager;

    public function __construct(DeliveryChanges $changes, LockManagerInterface $lockManager)
    {
        $this->changes = $changes;
        $this->lockManager = $lockManager;
    }

    public function execute(): void
    {
        if (!$this->lockManager->lock(self::LOCK, 0)) {
            return;
        }

        try {
            $this->changes->run(self::MAX_CHANGES);
        } finally {
            $this->lockManager->unlock(self::LOCK);
        }
    }
}
