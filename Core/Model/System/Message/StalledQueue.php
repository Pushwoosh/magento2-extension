<?php
declare(strict_types=1);

namespace Pushwoosh\Core\Model\System\Message;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Notification\MessageInterface;

/**
 * Consumers are off by default on Adobe Commerce Cloud, and then nothing queued ever reaches Pushwoosh.
 */
class StalledQueue implements MessageInterface
{
    // matches Magento\MysqlMq\Model\QueueManagement::MESSAGE_STATUS_NEW, a message no consumer has taken
    private const STATUS_NEW = 2;

    private const STALLED_MINUTES = 15;

    /**
     * @var ResourceConnection
     */
    private $resource;

    /**
     * @var AuthorizationInterface
     */
    private $authorization;

    /**
     * @var bool|null
     */
    private $stalled;

    public function __construct(ResourceConnection $resource, AuthorizationInterface $authorization)
    {
        $this->resource = $resource;
        $this->authorization = $authorization;
    }

    public function getIdentity()
    {
        return 'pushwoosh_stalled_queue';
    }

    public function isDisplayed()
    {
        return $this->authorization->isAllowed('Pushwoosh_Core::config_pushwoosh') && $this->isStalled();
    }

    public function getText()
    {
        return __(
            'Pushwoosh: messages in the pushwoosh.* queues have waited over %1 minutes, so customer data is not reaching Pushwoosh. '
            . 'Start the queue consumers (cron_consumers_runner in app/etc/env.php, or CRON_CONSUMERS_RUNNER in .magento.env.yaml on Adobe Commerce Cloud).',
            self::STALLED_MINUTES
        );
    }

    public function getSeverity()
    {
        return MessageInterface::SEVERITY_MAJOR;
    }

    private function isStalled(): bool
    {
        if ($this->stalled !== null) {
            return $this->stalled;
        }

        try {
            $connection = $this->resource->getConnection();
            $select = $connection->select()
                ->from(['status' => $this->resource->getTableName('queue_message_status')], [])
                ->join(['queue' => $this->resource->getTableName('queue')], 'queue.id = status.queue_id', [])
                ->where('queue.name LIKE ?', 'pushwoosh.%')
                ->where('status.status = ?', self::STATUS_NEW)
                ->where('status.updated_at < NOW() - INTERVAL ' . self::STALLED_MINUTES . ' MINUTE')
                ->columns(['found' => new \Zend_Db_Expr('1')])
                ->limit(1);
            $this->stalled = (bool)$connection->fetchOne($select);
        } catch (\Throwable $e) {
            // no MySQL queue tables (e.g. AMQP-only setup): nothing to report
            $this->stalled = false;
        }

        return $this->stalled;
    }
}
