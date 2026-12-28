<?php
declare(strict_types=1);

namespace Pushwoosh\Delivery\Plugin;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Pushwoosh\Delivery\Model\AttributeReader;
use Pushwoosh\Delivery\Model\UserIdAssigner;

// A shopper could send pw_user_id as a custom attribute and take over another profile, so saves outside
// the admin and the cron keep the stored value.
class ProtectDeliveryAttributes
{
    private const ATTRIBUTES = [UserIdAssigner::ATTRIBUTE, AddDeliveriesToContact::SENT_ATTRIBUTE];

    // async REST runs in the global area, so only the admin and the cron are trusted, not a list of shopper areas
    private const TRUSTED_AREAS = [Area::AREA_ADMINHTML, Area::AREA_CRONTAB];

    /**
     * @var State
     */
    private $state;

    /**
     * @var AttributeReader
     */
    private $attributeReader;

    public function __construct(State $state, AttributeReader $attributeReader)
    {
        $this->state = $state;
        $this->attributeReader = $attributeReader;
    }

    /**
     * @param string|null $passwordHash
     */
    public function beforeSave(CustomerRepositoryInterface $subject, CustomerInterface $customer, $passwordHash = null): array
    {
        if ($this->isTrustedArea()) {
            return [$customer, $passwordHash];
        }

        foreach (self::ATTRIBUTES as $code) {
            if ($customer->getCustomAttribute($code) !== null) {
                $stored = $customer->getId() ? $this->attributeReader->read((int)$customer->getId(), $code) : null;
                $customer->setCustomAttribute($code, $stored);
            }
        }

        return [$customer, $passwordHash];
    }

    private function isTrustedArea(): bool
    {
        try {
            return in_array($this->state->getAreaCode(), self::TRUSTED_AREAS, true);
        } catch (LocalizedException $e) {
            // no area: a CLI script or setup, run by the shop itself
            return true;
        }
    }
}
