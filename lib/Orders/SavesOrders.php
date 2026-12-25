<?php

namespace Masstech\Opotopo\Orders;

use Bitrix\Main\Application;
use Bitrix\Main\Result;
use RuntimeException;
use Throwable;

trait SavesOrders
{
    private const YES = 'Y';

    private const NO = 'N';

    private static function transactional(callable $work): void
    {
        $connection = Application::getConnection();
        $connection->startTransaction();
        try {
            $work();
            $connection->commitTransaction();
        } catch (Throwable $failure) {
            $connection->rollbackTransaction();

            throw $failure;
        }
    }

    private static function check(Result $result): void
    {
        if (! $result->isSuccess()) {
            throw new RuntimeException(implode('; ', $result->getErrorMessages()));
        }
    }
}
