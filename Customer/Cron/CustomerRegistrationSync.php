<?php
declare(strict_types=1);

namespace Pushwoosh\Customer\Cron;

use Pushwoosh\Customer\Model\Customer;

class CustomerRegistrationSync
{
    /**
     * @var Customer
     */
    private $customer;

    public function __construct(Customer $customer)
    {
        $this->customer = $customer;
    }

    public function execute(): void
    {
        $this->customer->syncPendingRegistrations();
    }
}
