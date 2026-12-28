<?php
declare(strict_types=1);

namespace Pushwoosh\Delivery\Plugin;

use Magento\Customer\Model\ResourceModel\Customer as CustomerResource;
use Pushwoosh\Customer\Model\Customer;
use Pushwoosh\Delivery\Model\AttributeReader;
use Pushwoosh\Delivery\Model\Config;
use Pushwoosh\Delivery\Model\DeliveryObject;
use Pushwoosh\Delivery\Model\DeliveryTable;
use Pushwoosh\Delivery\Model\UserIdAssigner;

// Every contact sync carries the whole list of active deliveries, so the tag is replaced, never patched.
class AddDeliveriesToContact
{
    // set once a non-empty list was sent, so the empty list that clears the tag goes only to customers that had one
    public const SENT_ATTRIBUTE = 'pw_delivery_sent';

    // the value SENT_ATTRIBUTE takes once the contact this sync builds is sent
    private const SENT_NEXT = 'pw_delivery_sent_next';

    /**
     * @var Config
     */
    private $config;

    /**
     * @var DeliveryTable
     */
    private $table;

    /**
     * @var UserIdAssigner
     */
    private $userIdAssigner;

    /**
     * @var AttributeReader
     */
    private $attributeReader;

    /**
     * @var CustomerResource
     */
    private $customerResource;

    public function __construct(
        Config $config,
        DeliveryTable $table,
        UserIdAssigner $userIdAssigner,
        AttributeReader $attributeReader,
        CustomerResource $customerResource
    ) {
        $this->config = $config;
        $this->table = $table;
        $this->userIdAssigner = $userIdAssigner;
        $this->attributeReader = $attributeReader;
        $this->customerResource = $customerResource;
    }

    /**
     * @param \Magento\Customer\Model\Customer $customer
     * @param int|string|null $storeId
     */
    public function afterContactBody(Customer $subject, array $contact, $customer, $storeId = null): array
    {
        $customer->unsetData(self::SENT_NEXT);
        $storeId = $storeId ?: $subject->resolveStoreId($customer);
        $tagName = $this->config->getTagName($storeId);
        if (!$customer->getId() || $tagName === '' || !$this->config->isEnabled($storeId) || !$this->table->exists()) {
            return $contact;
        }

        $rows = $this->table->getActiveRows((int)$customer->getId());
        if ($this->userIdAssigner->assign($customer, $rows)) {
            $contact['userId'] = $subject->getUserId($customer, $storeId, (string)$customer->getEmail());
        }

        $sent = (bool)$this->attributeReader->read((int)$customer->getId(), self::SENT_ATTRIBUTE);
        if (!$rows && !$sent) {
            return $contact;
        }

        $contact[$tagName] = array_map([DeliveryObject::class, 'fromRow'], $rows);
        if ((bool)$rows !== $sent) {
            $customer->setData(self::SENT_NEXT, $rows ? 1 : 0);
        }

        return $contact;
    }

    /**
     * @param mixed $result
     * @param \Magento\Customer\Model\Customer $customer
     */
    public function afterUpdateCustomer(Customer $subject, $result, $customer)
    {
        $this->saveSent($customer);

        return $result;
    }

    /**
     * @param mixed $result
     * @param \Magento\Customer\Model\Customer $customer
     */
    public function afterSyncRegisteredCustomer(Customer $subject, $result, $customer)
    {
        $this->saveSent($customer);

        return $result;
    }

    // Called only after a successful send: a failed one throws past the after-plugins and keeps the old value.
    private function saveSent($customer): void
    {
        if (!$customer->hasData(self::SENT_NEXT)) {
            return;
        }

        $customer->setData(self::SENT_ATTRIBUTE, (int)$customer->getData(self::SENT_NEXT));
        $customer->unsetData(self::SENT_NEXT);
        // saveAttribute leaves updated_at alone, so the update cron does not pick the customer up again
        $this->customerResource->saveAttribute($customer, self::SENT_ATTRIBUTE);
    }
}
