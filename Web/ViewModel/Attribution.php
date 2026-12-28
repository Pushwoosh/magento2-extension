<?php
declare(strict_types=1);

namespace Pushwoosh\Web\ViewModel;

use Magento\Framework\View\Element\Block\ArgumentInterface;
use Pushwoosh\Core\Helper\Data as CoreHelper;
use Pushwoosh\Core\Model\Attribution as AttributionModel;

class Attribution implements ArgumentInterface
{
    /**
     * @var CoreHelper
     */
    private $coreHelper;

    /**
     * @var AttributionModel
     */
    private $attribution;

    public function __construct(CoreHelper $coreHelper, AttributionModel $attribution)
    {
        $this->coreHelper = $coreHelper;
        $this->attribution = $attribution;
    }

    public function isEnabled(): bool
    {
        return $this->coreHelper->isEnabled() && $this->attribution->isEnabled();
    }

    public function getCookieName(): string
    {
        return AttributionModel::COOKIE;
    }

    public function getCookieMaxAge(): int
    {
        return $this->attribution->getCookieLifetimeDays() * 86400;
    }

    public function getMaxLength(): int
    {
        return AttributionModel::MAX_LENGTH;
    }

    public function getMaxClickIdLength(): int
    {
        return AttributionModel::MAX_CLICK_ID_LENGTH;
    }
}
