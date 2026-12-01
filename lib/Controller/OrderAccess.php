<?php

namespace Masstech\Opotopo\Controller;

use Bitrix\Main\Engine\ActionFilter\Base;
use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Sale\Order;
use Masstech\Opotopo\Admin\OrderBlock;
use Masstech\Opotopo\Orders\OrderRight;

final class OrderAccess extends Base
{
    public function __construct(private readonly string $operation)
    {
        parent::__construct();
    }

    public function onBeforeAction(Event $event): ?EventResult
    {
        $orderId = (int) ($this->getAction()->getArguments()['orderId'] ?? 0);
        $order = $orderId > 0 ? Order::load($orderId) : null;
        if ($order !== null && OrderRight::permits($order, $this->operation)) {
            return null;
        }
        $this->addError(new Error(OrderBlock::text('access_denied')));

        return new EventResult(EventResult::ERROR, null, null, $this);
    }
}
