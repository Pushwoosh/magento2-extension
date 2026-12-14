<?php
declare(strict_types=1);

namespace Pushwoosh\Customer\Model;

/**
 * Remembers which customer objects were inserted, since EAV clears isObjectNew() before save_commit_after.
 */
class NewCustomerRegistry
{
    /**
     * @var array<int, true>
     */
    private $objectIds = [];

    public function remember(object $customer): void
    {
        $this->objectIds[spl_object_id($customer)] = true;
    }

    public function take(object $customer): bool
    {
        $id = spl_object_id($customer);
        if (!isset($this->objectIds[$id])) {
            return false;
        }

        unset($this->objectIds[$id]);
        return true;
    }
}
