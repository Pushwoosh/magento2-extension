<?php
declare(strict_types=1);

namespace Pushwoosh\Delivery\Model;

use Magento\Customer\Model\Customer;
use Magento\Customer\Model\ResourceModel\Customer as CustomerResource;
use Pushwoosh\Core\Logger\Logger;

// Gives a customer a UserID once and keeps it: a changed UserID splits the Pushwoosh profile and its event history.
class UserIdAssigner
{
    public const ATTRIBUTE = 'pw_user_id';

    /**
     * @var CustomerResource
     */
    private $customerResource;

    /**
     * @var AttributeReader
     */
    private $attributeReader;

    /**
     * @var Logger
     */
    private $logger;

    public function __construct(CustomerResource $customerResource, AttributeReader $attributeReader, Logger $logger)
    {
        $this->customerResource = $customerResource;
        $this->attributeReader = $attributeReader;
        $this->logger = $logger;
    }

    // Returns whether the UserID was assigned now; $activeRows come oldest first.
    public function assign(Customer $customer, array $activeRows): bool
    {
        if (trim($this->read($customer)) !== '') {
            return false;
        }

        foreach ($activeRows as $row) {
            // the bare ACW ID: the mobile app sets the same value with setUserId
            $userId = trim((string)($row['acw_customer_id'] ?? ''));
            if ($userId === '') {
                continue;
            }

            $customer->setData(self::ATTRIBUTE, $userId);
            // saveAttribute leaves updated_at alone, so the update cron does not pick the customer up again
            $this->customerResource->saveAttribute($customer, self::ATTRIBUTE);
            $this->logger->info('MODULE Delivery: UserID assigned', [
                'customer_id' => $customer->getId(),
                'user_id' => $userId,
            ]);

            return true;
        }

        return false;
    }

    private function read(Customer $customer): string
    {
        if (!$customer->hasData(self::ATTRIBUTE)) {
            $customer->setData(self::ATTRIBUTE, $this->attributeReader->read((int)$customer->getId(), self::ATTRIBUTE));
        }

        return (string)$customer->getData(self::ATTRIBUTE);
    }
}
