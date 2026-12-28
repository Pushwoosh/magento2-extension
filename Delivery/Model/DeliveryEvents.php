<?php
declare(strict_types=1);

namespace Pushwoosh\Delivery\Model;

use Pushwoosh\Delivery\Model\Mview\ChangelogColumns;

// Turns one changelog row into the events it means; a change that touches no active delivery means none.
class DeliveryEvents
{
    public const STARTED = 'PW_SubscriptionStarted';
    public const CANCELED = 'PW_SubscriptionCanceled';
    public const DATE_CHANGED = 'PW_DeliveryDateChanged';

    // Returns [event name, attributes] pairs for one changelog row.
    public static function fromChange(array $change): array
    {
        $row = [];
        foreach (ChangelogColumns::ROW as $clColumn => $column) {
            $row[$column] = $change[$clColumn] ?? null;
        }
        $attributes = DeliveryObject::fromRow($row);
        $isActive = DeliveryTable::isActive($row['delivery_status']);
        $wasActive = DeliveryTable::isActive($change[ChangelogColumns::OLD_DELIVERY_STATUS] ?? null);

        switch (strtolower((string)($change[ChangelogColumns::OP] ?? ''))) {
            case 'insert':
                return $isActive ? [[self::STARTED, $attributes]] : [];
            case 'delete':
                return $wasActive ? [[self::CANCELED, $attributes + ['reason' => 'deleted']]] : [];
            case 'update':
                if ($isActive && !$wasActive) {
                    return [[self::STARTED, $attributes]];
                }
                if (!$isActive && $wasActive) {
                    return [[self::CANCELED, $attributes + ['reason' => 'status']]];
                }
                $oldDate = trim((string)($change[ChangelogColumns::OLD_NEXT_DELIVERY_DATE] ?? ''));
                if ($isActive && $oldDate !== ($attributes['next_delivery_date'] ?? '')) {
                    return [[self::DATE_CHANGED, $attributes + ['previous_next_delivery_date' => $oldDate]]];
                }
                return [];
        }

        return [];
    }
}
