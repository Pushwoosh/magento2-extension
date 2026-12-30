<?php
declare(strict_types=1);

namespace Pushwoosh\Delivery\Model;

// One delivery row in the shape of the object tag item and of the event attributes.
class DeliveryObject
{
    /** @return array<string, string> */
    public static function fromRow(array $row): array
    {
        return array_filter([
            'subscription_id' => self::text($row['subscription_id'] ?? null),
            'region' => self::text($row['region'] ?? null),
            'acw_customer_id' => self::text($row['acw_customer_id'] ?? null),
            'next_delivery_date' => self::text($row['next_delivery_date'] ?? null),
            'status' => strtolower(self::text($row['delivery_status'] ?? null)),
        ], 'strlen');
    }

    private static function text($value): string
    {
        return is_scalar($value) ? trim((string)$value) : '';
    }
}
