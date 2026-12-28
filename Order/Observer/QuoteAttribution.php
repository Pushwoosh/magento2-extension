<?php
declare(strict_types=1);

namespace Pushwoosh\Order\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Pushwoosh\Core\Model\Attribution;

// Keeps the cart's attribution current on every save made from the shopper's browser, for cart events.
class QuoteAttribution implements ObserverInterface
{
    /**
     * @var Attribution
     */
    private $attribution;

    public function __construct(Attribution $attribution)
    {
        $this->attribution = $attribution;
    }

    public function execute(Observer $observer)
    {
        $quote = $observer->getEvent()->getQuote();
        if (!$quote || !$this->attribution->isEnabled($quote->getStoreId())) {
            return;
        }

        $columns = $this->attribution->fromRequest();
        if ($columns) {
            $quote->addData($columns);
        }
    }
}
