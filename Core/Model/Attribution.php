<?php
declare(strict_types=1);

namespace Pushwoosh\Core\Model;

use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\State;
use Magento\Framework\DataObject;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Store\Model\ScopeInterface;

// Last-touch UTM and click ID the storefront keeps in the cookie pw_attribution, copied onto carts and orders.
class Attribution
{
    public const COOKIE = 'pw_attribution';
    public const XML_ENABLED = 'pushwoosh/attribution/enabled';
    public const XML_COOKIE_LIFETIME = 'pushwoosh/attribution/cookie_lifetime';

    /** Event attribute => quote and sales_order column */
    public const FIELDS = [
        'utm_source' => 'pw_utm_source',
        'utm_medium' => 'pw_utm_medium',
        'utm_campaign' => 'pw_utm_campaign',
        'utm_content' => 'pw_utm_content',
        'utm_term' => 'pw_utm_term',
        'click_id' => 'pw_click_id',
        'click_id_type' => 'pw_click_id_type',
    ];
    public const LANDING_COLUMN = 'pw_landing';
    public const CLICK_ID_TYPES = ['google', 'meta', 'tiktok'];
    public const MAX_LENGTH = 255;
    // an ad click ID is kept whole or not at all: a cut one matches no click
    public const MAX_CLICK_ID_LENGTH = 512;

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @var CookieManagerInterface
     */
    private $cookieManager;

    /**
     * @var State
     */
    private $appState;

    public function __construct(ScopeConfigInterface $scopeConfig, CookieManagerInterface $cookieManager, State $appState)
    {
        $this->scopeConfig = $scopeConfig;
        $this->cookieManager = $cookieManager;
        $this->appState = $appState;
    }

    public function isEnabled($storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_ENABLED, ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function getCookieLifetimeDays($storeId = null): int
    {
        $days = (int)$this->scopeConfig->getValue(self::XML_COOKIE_LIFETIME, ScopeInterface::SCOPE_STORE, $storeId);

        return $days > 0 ? $days : 30;
    }

    // Column => value from the request cookie; empty without a usable cookie and in the admin.
    public function fromRequest(): array
    {
        try {
            // the admin's own browser carries the cookie of the storefront visits it made
            if ($this->appState->getAreaCode() === Area::AREA_ADMINHTML) {
                return [];
            }
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            return [];
        }

        $raw = $this->cookieManager->getCookie(self::COOKIE);
        $cookie = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($cookie)) {
            return [];
        }

        $columns = [];
        foreach (self::FIELDS as $key => $column) {
            $value = $key === 'click_id'
                ? $this->clean($cookie[$key] ?? null, self::MAX_CLICK_ID_LENGTH, true)
                : $this->clean($cookie[$key] ?? null, self::MAX_LENGTH);
            if ($value !== '') {
                $columns[$column] = $value;
            }
        }
        if (!in_array($columns[self::FIELDS['click_id_type']] ?? '', self::CLICK_ID_TYPES, true)
            || !isset($columns[self::FIELDS['click_id']])
        ) {
            unset($columns[self::FIELDS['click_id']], $columns[self::FIELDS['click_id_type']]);
        }
        if (!$columns) {
            return [];
        }

        // the cookie is written whole on every tagged visit, so columns it lacks are cleared, not kept
        $columns += array_fill_keys(array_values(self::FIELDS), null);
        $landing = $this->clean($cookie['landing'] ?? null, self::MAX_LENGTH);
        $columns[self::LANDING_COLUMN] = $landing !== '' ? $landing : null;

        return $columns;
    }

    // Copies the stored attribution of one entity (quote, order) onto another.
    public function copy(DataObject $from, DataObject $to): void
    {
        foreach ($this->columns() as $column) {
            $to->setData($column, $from->getData($column));
        }
    }

    // Event attributes from the stored columns, empty ones left out.
    public function toEventData(DataObject $source): array
    {
        $data = [];
        foreach (self::FIELDS as $key => $column) {
            $value = (string)$source->getData($column);
            if ($value !== '') {
                $data[$key] = $value;
            }
        }

        return $data;
    }

    public function columns(): array
    {
        return array_merge(array_values(self::FIELDS), [self::LANDING_COLUMN]);
    }

    private function clean($value, int $maxLength, bool $dropIfLonger = false): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        // 4-byte characters (emoji) would cut the value short in utf8mb3 columns
        $value = trim((string)preg_replace('/[\x00-\x1F\x7F\x{10000}-\x{10FFFF}]/u', '', (string)$value));

        if (mb_strlen($value) <= $maxLength) {
            return $value;
        }

        return $dropIfLonger ? '' : mb_substr($value, 0, $maxLength);
    }
}
