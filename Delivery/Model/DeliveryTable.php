<?php
declare(strict_types=1);

namespace Pushwoosh\Delivery\Model;

use Magento\Framework\App\ResourceConnection;

// The table is created and filled by the shop, not by this extension, so it may be missing.
class DeliveryTable
{
    public const NAME = 'pushwoosh_customer_delivery';

    public const STATUS_ACTIVE = 'active';

    // the shop's table may lack it
    public const SUBSCRIPTION_ID = 'subscription_id';

    /**
     * @var ResourceConnection
     */
    private $resource;

    /**
     * @var bool|null
     */
    private $exists;

    public function __construct(ResourceConnection $resource)
    {
        $this->resource = $resource;
    }

    public function exists(): bool
    {
        if ($this->exists === null) {
            $this->exists = $this->resource->getConnection()->isTableExists($this->getName());
        }

        return $this->exists;
    }

    public function getName(): string
    {
        return $this->resource->getTableName(self::NAME);
    }

    public static function isActive($status): bool
    {
        return strtolower(trim((string)$status)) === self::STATUS_ACTIVE;
    }

    // Active rows of the customer, oldest first; all columns, as naming a missing subscription_id would fail.
    public function getActiveRows(int $customerId): array
    {
        if (!$this->exists()) {
            return [];
        }

        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->getName())
            ->where('customer_id = ?', $customerId)
            ->order('entity_id ASC');

        return array_values(array_filter(
            $connection->fetchAll($select),
            static function (array $row): bool {
                return self::isActive($row['delivery_status'] ?? null);
            }
        ));
    }

    /** @return int[] */
    public function getCustomerIdsAfter(int $afterCustomerId, int $limit): array
    {
        if (!$this->exists()) {
            return [];
        }

        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->distinct(true)
            ->from($this->getName(), ['customer_id'])
            ->where('customer_id > ?', $afterCustomerId)
            ->order('customer_id ASC')
            ->limit($limit);

        return array_map('intval', $connection->fetchCol($select));
    }
}
