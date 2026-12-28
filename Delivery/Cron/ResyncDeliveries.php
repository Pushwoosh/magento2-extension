<?php
declare(strict_types=1);

namespace Pushwoosh\Delivery\Cron;

use GuzzleHttp\Exception\GuzzleException;
use Magento\Framework\FlagManager;
use Pushwoosh\Core\Helper\Curl;
use Pushwoosh\Core\Logger\Logger;
use Pushwoosh\Customer\Model\Config\CronConfig;
use Pushwoosh\Customer\Model\Customer;
use Pushwoosh\Delivery\Model\AttributeReader;
use Pushwoosh\Delivery\Model\Config;
use Pushwoosh\Delivery\Model\DeliveryTable;
use Pushwoosh\Delivery\Plugin\AddDeliveriesToContact;

// Resends a batch an hour, in turn, every customer of the table and every one that was sent a non-empty tag,
// so a change the triggers missed (a truncated table, a moved row) reaches the tag within one round.
class ResyncDeliveries
{
    private const CURSOR_FLAG = 'pushwoosh_delivery_resync_customer';

    /**
     * @var DeliveryTable
     */
    private $table;

    /**
     * @var AttributeReader
     */
    private $attributeReader;

    /**
     * @var Customer
     */
    private $customer;

    /**
     * @var Config
     */
    private $config;

    /**
     * @var FlagManager
     */
    private $flagManager;

    /**
     * @var Logger
     */
    private $logger;

    public function __construct(
        DeliveryTable $table,
        AttributeReader $attributeReader,
        Customer $customer,
        Config $config,
        FlagManager $flagManager,
        Logger $logger
    ) {
        $this->table = $table;
        $this->attributeReader = $attributeReader;
        $this->customer = $customer;
        $this->config = $config;
        $this->flagManager = $flagManager;
        $this->logger = $logger;
    }

    public function execute(): void
    {
        $cursor = (int)$this->flagManager->getFlagData(self::CURSOR_FLAG);
        $customerIds = $this->nextCustomerIds($cursor, $this->config->getResyncBatch());
        if (!$customerIds) {
            // the round is over, the next run starts from the first customer
            $cursor = 0;
        }

        foreach ($customerIds as $customerId) {
            try {
                $this->resend($customerId);
            } catch (\Throwable $e) {
                // Curl has logged a request error itself
                if (!$e instanceof GuzzleException) {
                    $this->logger->error('MODULE Delivery: resync failed', [
                        'customer_id' => $customerId,
                        'error' => $e->getMessage(),
                    ]);
                }
                if (Curl::isPushwooshUnavailable($e)) {
                    break;
                }
            }
            $cursor = $customerId;
        }
        $this->flagManager->saveFlag(self::CURSOR_FLAG, $cursor);
    }

    /** @return int[] */
    private function nextCustomerIds(int $afterCustomerId, int $limit): array
    {
        $ids = array_unique(array_merge(
            $this->table->getCustomerIdsAfter($afterCustomerId, $limit),
            $this->attributeReader->customerIdsWithValue(AddDeliveriesToContact::SENT_ATTRIBUTE, '1', $afterCustomerId, $limit)
        ));
        sort($ids);

        return array_slice($ids, 0, $limit);
    }

    private function resend(int $customerId): void
    {
        $customer = $this->customer->getCustomerById($customerId);
        if (!$customer->getId()) {
            return;
        }
        // a pending registration is sent by the Customer module, with PW_CustomerRegistered
        if (in_array((int)$customer->getData(Customer::PW_SYNC_STATUS), CronConfig::REGISTRATION_STATUSES, true)) {
            return;
        }

        $storeId = $this->customer->resolveStoreId($customer);
        if ($this->config->isEnabled($storeId)) {
            $this->customer->updateCustomer($customer, $storeId);
        }
    }
}
