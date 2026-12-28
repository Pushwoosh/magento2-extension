<?php
declare(strict_types=1);

namespace Pushwoosh\Delivery\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Config
{
    private const ENABLED = 'pushwoosh/delivery/enabled';
    private const TAG_NAME = 'pushwoosh/delivery/tag_name';
    private const SEND_EVENTS = 'pushwoosh/delivery/send_events';
    private const RESYNC_BATCH = 'pushwoosh/delivery/resync_batch';

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    public function __construct(ScopeConfigInterface $scopeConfig)
    {
        $this->scopeConfig = $scopeConfig;
    }

    public function isEnabled($storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(self::ENABLED, ScopeInterface::SCOPE_STORES, $storeId);
    }

    public function getTagName($storeId = null): string
    {
        return trim((string)$this->scopeConfig->getValue(self::TAG_NAME, ScopeInterface::SCOPE_STORES, $storeId));
    }

    public function isEventsEnabled($storeId = null): bool
    {
        return $this->isEnabled($storeId)
            && $this->scopeConfig->isSetFlag(self::SEND_EVENTS, ScopeInterface::SCOPE_STORES, $storeId);
    }

    public function getResyncBatch(): int
    {
        return max(1, (int)$this->scopeConfig->getValue(self::RESYNC_BATCH));
    }
}
