<?php
declare(strict_types=1);

namespace Pushwoosh\Customer\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Pushwoosh\Customer\Model\NewCustomerRegistry;

class CustomerSaveBefore implements ObserverInterface
{
    /**
     * @var NewCustomerRegistry
     */
    private $registry;

    public function __construct(NewCustomerRegistry $registry)
    {
        $this->registry = $registry;
    }

    public function execute(Observer $observer)
    {
        $customer = $observer->getEvent()->getData('customer');
        if ($customer && $customer->isObjectNew()) {
            $this->registry->remember($customer);
        }
    }
}
