<?php

namespace Masstech\Opotopo\Orders;

use Bitrix\Catalog\Config\State;
use Bitrix\Catalog\Model\Product;
use Bitrix\Catalog\ProductTable;
use Bitrix\Sale\BasketItem;
use Bitrix\Sale\Internals\Catalog\Provider;
use Bitrix\Sale\Order;
use Bitrix\Sale\Payment;
use Bitrix\Sale\PriceMaths;
use Bitrix\Sale\Shipment;
use Bitrix\Sale\ShipmentItem;
use Masstech\Opotopo\Tables\PurchaseTable;
use Masstech\Opotopo\Vendor\Opotopo\SellerApi\Api\Model\FulfillmentResponseDto;

// OTO-CLI-0080
final class OrderSettlement
{
    use SavesOrders;

    private const QUANTITY_STEP = 0.001;

    private const MONEY_STEP = 0.01;

    public static function settle(int $orderId, FulfillmentResponseDto $fulfillment): void
    {
        $order = Order::load($orderId);
        $changes = self::changes($order, $fulfillment);
        if ($changes === []) {
            return;
        }
        self::transactional(static function () use ($orderId, $fulfillment, $order, $changes): void {
            $status = $order->getField('STATUS_ID');
            $shipments = self::unship($order, $changes);
            $unlisted = [];
            foreach ($changes as [$item, $quantity]) {
                if (! self::unlisted($item)) {
                    continue;
                }
                $unlisted[] = $item->getId();
                if (in_array(self::shipmentOf($order, $item)?->getId(), $shipments, true)) {
                    self::restock($item, $item->getQuantity() - $quantity);
                }
            }
            $order = Order::load($orderId);
            foreach (self::changes($order, $fulfillment) as [$item, $quantity, $sum]) {
                if ($quantity < self::QUANTITY_STEP) {
                    self::check($item->delete());

                    continue;
                }
                if (self::moved($item, $quantity)) {
                    self::resize($order, $item, $quantity, in_array($item->getId(), $unlisted, true));
                }
                self::check($item->setFields(['PRICE' => $sum / $quantity, 'BASE_PRICE' => $sum / $quantity]));
            }
            self::repay($order);
            self::ship($order, $shipments);
            self::check($order->setField('STATUS_ID', $status));
            self::check($order->save());
        });
    }

    // OTO-CLI-0078
    public static function cancel(Order $order, FulfillmentResponseDto $fulfillment): void
    {
        self::transactional(static function () use ($order, $fulfillment): void {
            foreach (self::purchases($order, $fulfillment) as [$item, $line]) {
                if ($line['restockedQuantity'] < $line['quantity']) {
                    self::check($item->setField('PRODUCT_PROVIDER_CLASS', ''));
                }
            }
            $shipped = [];
            foreach ($order->getShipmentCollection()->getNotSystemItems() as $shipment) {
                if ($shipment->isShipped()) {
                    self::check($shipment->setField('DEDUCTED', self::NO));
                    foreach ($shipment->getShipmentItemCollection() as $shipmentItem) {
                        $shipped[] = $shipmentItem->getBasketItem();
                    }
                }
            }
            foreach ($order->getPaymentCollection() as $payment) {
                self::check($payment->setPaid(self::NO));
            }
            self::check($order->save());
            foreach (array_filter($shipped, self::unlisted(...)) as $item) {
                self::restock($item, $item->getQuantity());
            }
            self::check($order->setField('CANCELED', self::YES));
            self::check($order->save());
        });
    }

    /**
     * @return iterable<array{BasketItem, array}>
     */
    private static function purchases(Order $order, FulfillmentResponseDto $fulfillment): iterable
    {
        $lines = array_column($fulfillment['items'], null, 'id');
        $purchases = PurchaseTable::getList(['select' => ['PURCHASE_ID', 'BASKET_ID'], 'filter' => ['=ORDER_ID' => $order->getId()]]);
        foreach ($purchases as $purchase) {
            $item = $order->getBasket()->getItemById((int) $purchase['BASKET_ID']);
            $line = $lines[$purchase['PURCHASE_ID']] ?? null;
            if ($item !== null && $line !== null) {
                yield [$item, $line];
            }
        }
    }

    /**
     * @return list<array{BasketItem, float, float}>
     */
    private static function changes(Order $order, FulfillmentResponseDto $fulfillment): array
    {
        $changes = [];
        foreach (self::purchases($order, $fulfillment) as [$item, $line]) {
            $quantity = $line['quantity'] - $line['restockedQuantity'];
            $sum = $line['amount'] * max(0, 1 - $line['refundedQuantity'] / $line['quantity']);
            if (self::moved($item, $quantity) || abs($item->getPrice() - PriceMaths::roundPrecision($sum / $quantity)) >= self::MONEY_STEP) {
                $changes[] = [$item, $quantity, $sum];
            }
        }

        return $changes;
    }

    private static function moved(BasketItem $item, float $quantity): bool
    {
        return abs($item->getQuantity() - $quantity) >= self::QUANTITY_STEP;
    }

    /**
     * @param  list<array{BasketItem, float, float}>  $changes
     * @return list<int>
     */
    private static function unship(Order $order, array $changes): array
    {
        $shipments = [];
        foreach ($changes as [$item, $quantity]) {
            $shipment = self::shipmentOf($order, $item);
            if (self::moved($item, $quantity) && $shipment?->isShipped()) {
                self::check($shipment->setField('DEDUCTED', self::NO));
                $shipments[$shipment->getId()] = $shipment;
            }
        }
        if ($shipments !== []) {
            self::check($order->save());
            // OTO-CLI-0174
            foreach ($shipments as $shipment) {
                self::check($shipment->tryUnreserve());
            }
            self::check($order->save());
        }

        return array_keys($shipments);
    }

    /**
     * @param  list<int>  $shipments
     */
    private static function ship(Order $order, array $shipments): void
    {
        // OTO-CLI-0173
        Provider::setIgnoreErrors(true);
        try {
            foreach ($order->getShipmentCollection()->getNotSystemItems() as $shipment) {
                if (in_array($shipment->getId(), $shipments, true) && ! $shipment->getShipmentItemCollection()->isEmpty()) {
                    self::check($shipment->setField('DEDUCTED', self::YES));
                }
            }
        } finally {
            Provider::setIgnoreErrors(false);
        }
    }

    // OTO-CLI-0173
    private static function unlisted(BasketItem $item): bool
    {
        return ! isset(Provider::getAvailableQuantityAndPriceByBasketItem($item)->getData()['AVAILABLE_QUANTITY']);
    }

    // OTO-CLI-0173
    private static function restock(BasketItem $item, float $quantity): void
    {
        $product = ProductTable::getRow(['select' => ['QUANTITY', 'QUANTITY_TRACE'], 'filter' => ['=ID' => $item->getProductId()]]);
        if ($product !== null && $product['QUANTITY_TRACE'] === ProductTable::STATUS_YES && ! State::isUsedInventoryManagement()) {
            self::check(Product::update($item->getProductId(), ['QUANTITY' => $product['QUANTITY'] + $quantity]));
        }
    }

    private static function resize(Order $order, BasketItem $item, float $quantity, bool $unlisted): void
    {
        $provider = $item->getField('PRODUCT_PROVIDER_CLASS');
        if ($unlisted) {
            self::check($item->setField('PRODUCT_PROVIDER_CLASS', ''));
        }
        $shipped = self::shipmentOf($order, $item)?->getShipmentItemCollection()->getItemByBasketCode($item->getBasketCode());
        if ($shipped !== null) {
            self::unstore($shipped, $shipped->getQuantity() - $quantity);
            self::check($shipped->setQuantity($quantity));
        }
        self::check($item->setField('QUANTITY', $quantity));
        self::check($item->setField('PRODUCT_PROVIDER_CLASS', $provider));
    }

    // OTO-CLI-0174
    private static function unstore(ShipmentItem $shipped, float $quantity): void
    {
        foreach (array_reverse(iterator_to_array($shipped->getShipmentItemStoreCollection() ?? [])) as $stored) {
            $taken = min($quantity, $stored->getQuantity());
            if ($taken < self::QUANTITY_STEP) {
                return;
            }
            self::check($taken < $stored->getQuantity() ? $stored->setField('QUANTITY', $stored->getQuantity() - $taken) : $stored->delete());
            $quantity -= $taken;
        }
    }

    private static function shipmentOf(Order $order, BasketItem $item): ?Shipment
    {
        foreach ($order->getShipmentCollection()->getNotSystemItems() as $shipment) {
            if ($shipment->getShipmentItemCollection()->getItemByBasketCode($item->getBasketCode()) !== null) {
                return $shipment;
            }
        }

        return null;
    }

    private static function repay(Order $order): void
    {
        /** @var Payment $payment */
        foreach ($order->getPaymentCollection() as $payment) {
            if ($payment->isPaid()) {
                self::check($payment->setPaid(self::NO));
            }
            self::check($payment->setField('SUM', $order->getPrice()));
            if ($order->getPrice() > 0) {
                self::check($payment->setPaid(self::YES));
            }
        }
    }
}
