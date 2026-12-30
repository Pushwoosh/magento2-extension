<?php
declare(strict_types=1);

namespace Pushwoosh\Delivery\Model\Mview;

use Magento\Framework\DB\Ddl\Table;
use Magento\Framework\DB\Ddl\Trigger;
use Magento\Framework\Mview\View\Subscription;
use Magento\Framework\Mview\ViewInterface;
use Pushwoosh\Delivery\Model\DeliveryTable;

// Writes the operation and the row values, old and new, to the changelog; Magento writes only the customer ID.
class DeliverySubscription extends Subscription
{
    public function create(bool $save = true)
    {
        // a subscription_id column added since the last setup:upgrade may be missing from the cached table description
        $this->connection->resetDdlCache($this->getDeliveryTable());
        $this->addChangelogColumns();

        return parent::create($save);
    }

    protected function prepareColumns(ViewInterface $view, string $event): array
    {
        $columns = parent::prepareColumns($view, $event);
        $isInsert = $event === Trigger::EVENT_INSERT;
        $rowPrefix = $event === Trigger::EVENT_DELETE ? 'OLD.' : 'NEW.';

        $values = [ChangelogColumns::OP => $this->connection->quote(strtolower($event))];
        foreach (ChangelogColumns::ROW as $clColumn => $column) {
            $values[$clColumn] = $column === DeliveryTable::SUBSCRIPTION_ID && !$this->hasSubscriptionId()
                ? 'NULL'
                : $rowPrefix . $this->connection->quoteIdentifier($column);
        }
        foreach (ChangelogColumns::OLD as $clColumn => $column) {
            $values[$clColumn] = $isInsert ? 'NULL' : 'OLD.' . $this->connection->quoteIdentifier($column);
        }

        foreach ($values as $clColumn => $value) {
            $columns['column_names'][$clColumn] = $this->connection->quoteIdentifier($clColumn);
            $columns['column_values'][$clColumn] = $value;
        }

        return $columns;
    }

    private function getDeliveryTable(): string
    {
        return $this->resource->getTableName(DeliveryTable::NAME);
    }

    private function hasSubscriptionId(): bool
    {
        return $this->connection->tableColumnExists($this->getDeliveryTable(), DeliveryTable::SUBSCRIPTION_ID);
    }

    private function addChangelogColumns(): void
    {
        $table = $this->resource->getTableName($this->getView()->getChangelog()->getName());
        if (!$this->connection->isTableExists($table)) {
            return;
        }

        $existing = $this->connection->describeTable($table);
        foreach (ChangelogColumns::all() as $column) {
            if (!isset($existing[$column])) {
                $this->connection->addColumn($table, $column, [
                    'type' => Table::TYPE_TEXT,
                    'length' => 255,
                    'nullable' => true,
                    'comment' => 'Pushwoosh delivery change',
                ]);
            }
        }
    }
}
