<?php
declare(strict_types=1);

namespace Pushwoosh\Order\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Pushwoosh\Core\Model\Attribution;

// Stores the attribution on the order when it is placed: the order reaches Pushwoosh later, without the cookie.
class OrderAttribution implements ObserverInterface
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
        $order = $observer->getEvent()->getOrder();
        $quote = $observer->getEvent()->getQuote();
        if (!$order || !$this->attribution->isEnabled($order->getStoreId())) {
            return;
        }

        $columns = $this->attribution->fromRequest();
        if ($columns) {
            $order->addData($columns);
        } elseif ($quote) {
            $this->attribution->copy($quote, $order);
        }
    }
}
