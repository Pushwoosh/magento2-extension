<?php
declare(strict_types=1);

namespace Pushwoosh\Customer\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\MessageQueue\PublisherInterface;
use Pushwoosh\Core\Logger\Logger as PushwooshLogger;
use Pushwoosh\Customer\Helper\Data as CustomerHelper;
use Pushwoosh\Customer\Model\Customer;
use Pushwoosh\Customer\Model\NewCustomerRegistry;
use Pushwoosh\Customer\Model\Queue\CustomerSyncConsumer;

/**
 * Model-level save events fire for the repository and for direct ResourceModel saves (SSO, imports) alike.
 */
class CustomerRegisteredSync implements ObserverInterface
{
    /**
     * @var NewCustomerRegistry
     */
    private $registry;

    /**
     * @var CustomerHelper
     */
    private $customerHelper;

    /**
     * @var Customer
     */
    private $customer;

    /**
     * @var PublisherInterface
     */
    private $publisher;

    /**
     * @var PushwooshLogger
     */
    private $logger;

    public function __construct(
        NewCustomerRegistry $registry,
        CustomerHelper $customerHelper,
        Customer $customer,
        PublisherInterface $publisher,
        PushwooshLogger $logger
    ) {
        $this->registry = $registry;
        $this->customerHelper = $customerHelper;
        $this->customer = $customer;
        $this->publisher = $publisher;
        $this->logger = $logger;
    }

    public function execute(Observer $observer)
    {
        $customer = $observer->getEvent()->getData('customer');
        if (!$customer || !$this->registry->take($customer) || !$customer->getId()
            || !$this->customerHelper->isCustomerSyncingEnabled()) {
            return;
        }

        try {
            $this->customer->markRegistrationPending($customer->getId());
            $this->publisher->publish(CustomerSyncConsumer::TOPIC_REGISTERED, (string)$customer->getId());
        } catch (\Throwable $e) {
            $this->logger->error('MODULE Customer: cannot queue customer registration', ['customer_id' => $customer->getId(), 'error' => $e->getMessage()]);
        }
    }
}
