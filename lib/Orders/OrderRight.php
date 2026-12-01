<?php

namespace Masstech\Opotopo\Orders;

use Bitrix\Sale\Order;
use Bitrix\Sale\OrderStatus;

final class OrderRight
{
    public const VIEW = 'view';

    public const UPDATE = 'update';

    public const CANCEL = 'cancel';

    private const MODULE = 'sale';

    private const MODULE_RIGHT = 'U';

    public static function permits(Order $order, string $operation): bool
    {
        global $APPLICATION, $USER;

        return $APPLICATION->GetGroupRight(self::MODULE) >= self::MODULE_RIGHT
            && in_array($order->getField('STATUS_ID'), OrderStatus::getStatusesUserCanDoOperations((int) $USER->GetID(), [$operation]), true);
    }
}
