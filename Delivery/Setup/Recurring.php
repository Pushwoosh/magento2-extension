<?php
declare(strict_types=1);

namespace Pushwoosh\Delivery\Setup;

use Magento\Framework\Mview\ViewInterfaceFactory;
use Magento\Framework\Setup\InstallSchemaInterface;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Pushwoosh\Delivery\Model\DeliveryTable;
use Pushwoosh\Delivery\Model\Mview\DeliveryChanges;

// Watches the table only where the shop has it: triggers on a missing table fail. Every setup:upgrade
// recreates them, so a table added or recreated by the shop is picked up.
class Recurring implements InstallSchemaInterface
{
    /**
     * @var ViewInterfaceFactory
     */
    private $viewFactory;

    /**
     * @var DeliveryTable
     */
    private $table;

    public function __construct(ViewInterfaceFactory $viewFactory, DeliveryTable $table)
    {
        $this->viewFactory = $viewFactory;
        $this->table = $table;
    }

    public function install(SchemaSetupInterface $setup, ModuleContextInterface $context)
    {
        $view = $this->viewFactory->create()->load(DeliveryChanges::VIEW_ID);
        if (!$this->table->exists()) {
            // A view left enabled makes Magento's TriggerCleaner recreate triggers on the dropped table
            $view->unsubscribe();
            return;
        }

        if ($view->isEnabled()) {
            // Magento 2.4.8 drops the changelog on unsubscribe by default, losing changes the cron has not sent yet
            $view->unsubscribe(false);
        }
        $view->subscribe();
    }
}
