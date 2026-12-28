<?php
declare(strict_types=1);

namespace Pushwoosh\Delivery\Model;

use Magento\Customer\Model\ResourceModel\Customer as CustomerResource;

// Reads one customer attribute from its table: cron collections load only some attributes.
class AttributeReader
{
    /**
     * @var CustomerResource
     */
    private $customerResource;

    public function __construct(CustomerResource $customerResource)
    {
        $this->customerResource = $customerResource;
    }

    public function read(int $customerId, string $code): ?string
    {
        $attribute = $this->customerResource->getAttribute($code);
        if (!$attribute || !$customerId) {
            return null;
        }

        $connection = $this->customerResource->getConnection();
        $value = $connection->fetchOne(
            $connection->select()
                ->from($attribute->getBackendTable(), ['value'])
                ->where('attribute_id = ?', (int)$attribute->getId())
                ->where('entity_id = ?', $customerId)
        );

        return $value === false || $value === null ? null : (string)$value;
    }

    /** @return int[] */
    public function customerIdsWithValue(string $code, string $value, int $afterCustomerId, int $limit): array
    {
        $attribute = $this->customerResource->getAttribute($code);
        if (!$attribute) {
            return [];
        }

        $connection = $this->customerResource->getConnection();

        return array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($attribute->getBackendTable(), ['entity_id'])
                ->where('attribute_id = ?', (int)$attribute->getId())
                ->where('value = ?', $value)
                ->where('entity_id > ?', $afterCustomerId)
                ->order('entity_id ASC')
                ->limit($limit)
        ));
    }
}
