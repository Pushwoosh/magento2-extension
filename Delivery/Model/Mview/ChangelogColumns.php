<?php
declare(strict_types=1);

namespace Pushwoosh\Delivery\Model\Mview;

use Pushwoosh\Delivery\Model\DeliveryTable;

// Columns the delivery triggers add to the changelog besides the customer ID.
final class ChangelogColumns
{
    public const OP = 'pw_op';

    public const OLD_NEXT_DELIVERY_DATE = 'pw_old_next_delivery_date';
    public const OLD_DELIVERY_STATUS = 'pw_old_delivery_status';

    // changelog column => table column, from the new row on insert and update, from the old one on delete
    public const ROW = [
        'pw_subscription_id' => DeliveryTable::SUBSCRIPTION_ID,
        'pw_region' => 'region',
        'pw_acw_customer_id' => 'acw_customer_id',
        'pw_next_delivery_date' => 'next_delivery_date',
        'pw_delivery_status' => 'delivery_status',
    ];

    // changelog column => table column, from the old row on update and delete
    public const OLD = [
        self::OLD_NEXT_DELIVERY_DATE => 'next_delivery_date',
        self::OLD_DELIVERY_STATUS => 'delivery_status',
    ];

    public static function all(): array
    {
        return array_merge([self::OP], array_keys(self::ROW), array_keys(self::OLD));
    }
}
