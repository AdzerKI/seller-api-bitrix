<?php

namespace Masstech\Opotopo\Orders;

use Bitrix\Catalog\Product\CatalogProvider;
use Bitrix\Main\Application;
use Bitrix\Main\Localization\Loc;
use Bitrix\Sale\Basket;
use Bitrix\Sale\BasketItem;
use Bitrix\Sale\Delivery\Services\EmptyDeliveryService;
use Bitrix\Sale\Delivery\Services\Manager as DeliveryManager;
use Bitrix\Sale\Fuser;
use Bitrix\Sale\Order;
use Bitrix\Sale\OrderStatus;
use Bitrix\Sale\PaySystem\Manager as PaySystemManager;
use Masstech\Opotopo\Catalog\ProductCatalog;
use Masstech\Opotopo\Catalog\ProductRecord;
use Masstech\Opotopo\Catalog\VariantRecord;
use Masstech\Opotopo\Settings;
use Masstech\Opotopo\Sync;
use Masstech\Opotopo\Sync\TableItemStore;
use Masstech\Opotopo\Tables\OrderTable;
use Masstech\Opotopo\Tables\PurchaseTable;
use Masstech\Opotopo\Vendor\Opotopo\SellerApi\Api\LogisticsApi;
use Masstech\Opotopo\Vendor\Opotopo\SellerApi\Api\Model\CancelFulfillmentRequestDto;
use Masstech\Opotopo\Vendor\Opotopo\SellerApi\Api\Model\CarrierPointResponseDto;
use Masstech\Opotopo\Vendor\Opotopo\SellerApi\Api\Model\DispatchFulfillmentRequestDto;
use Masstech\Opotopo\Vendor\Opotopo\SellerApi\Api\Model\FulfillmentResponseDto;
use Masstech\Opotopo\Vendor\Opotopo\SellerApi\Api\Model\HandOverFulfillmentRequestDto;
use Masstech\Opotopo\Vendor\Opotopo\SellerApi\Api\OrderApi;
use Masstech\Opotopo\Vendor\Opotopo\SellerApi\Currency;
use Masstech\Opotopo\Vendor\Opotopo\SellerApi\Orders\CourierDay;
use Masstech\Opotopo\Vendor\Opotopo\SellerApi\Orders\DispatchForm;
use Masstech\Opotopo\Vendor\Opotopo\SellerApi\SellerApiClient;
use Masstech\Opotopo\Vendor\Opotopo\SellerApi\Webhooks\FulfillmentStatusChanged;
use Masstech\Opotopo\Vendor\Opotopo\SellerApi\Webhooks\PurchaseCreated;
use Masstech\Opotopo\Vendor\Opotopo\SellerApi\Webhooks\PurchaseRevoked;
use Masstech\Opotopo\Vendor\Opotopo\SellerApi\Webhooks\ReturnStatusChanged;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class PlatformOrders
{
    use SavesOrders;

    private const LOCK = Settings::PREFIX.'_fulfillment_';

    private const LOCK_WAIT = 10;

    private const PENDING = 'PENDING';

    private const RECEIVED = 'RECEIVED';

    private const CANCELLED = 'CANCELLED';

    private const PROVIDER_MODULE = 'catalog';

    private const LINE_SEPARATOR = "\n";

    private const NAME_SEPARATOR = ' — ';

    private readonly OrderApi $api;

    public function __construct(
        private readonly SellerApiClient $client,
        private readonly TableItemStore $items,
        private readonly ProductCatalog $catalog,
    ) {
        $this->api = new OrderApi($client);
    }

    public function __invoke(PurchaseCreated|PurchaseRevoked|FulfillmentStatusChanged|ReturnStatusChanged $event): void
    {
        $fulfillmentId = $event instanceof PurchaseRevoked ? self::fulfillmentOf($event->purchaseId) : $event->fulfillmentId;
        if ($fulfillmentId === null) {
            return;
        }
        self::locked($fulfillmentId, function () use ($event, $fulfillmentId): void {
            $orderId = self::orderId($fulfillmentId);
            if ($orderId === null && ! $event instanceof PurchaseCreated) {
                return;
            }
            // OTO-CLI-0168
            $fulfillment = $this->api->fulfillmentGetById($fulfillmentId);
            $orderId ??= $this->create($fulfillment);
            if ($orderId !== null) {
                $this->follow($orderId, $fulfillment);
            }
        });
    }

    public static function orderId(string $fulfillmentId): ?int
    {
        $row = OrderTable::getRow(['select' => ['ORDER_ID'], 'filter' => ['=FULFILLMENT_ID' => $fulfillmentId]]);

        return $row === null ? null : (int) $row['ORDER_ID'];
    }

    public static function status(int $orderId): ?string
    {
        return OrderTable::getByPrimary($orderId, ['select' => ['STATUS']])->fetch()['STATUS'] ?? null;
    }

    public static function fulfillmentId(int $orderId): ?string
    {
        return OrderTable::getByPrimary($orderId, ['select' => ['FULFILLMENT_ID']])->fetch()['FULFILLMENT_ID'] ?? null;
    }

    public function fulfillment(int $orderId): FulfillmentResponseDto
    {
        return $this->api->fulfillmentGetById(self::platformId($orderId));
    }

    /**
     * @return list<CarrierPointResponseDto>
     */
    public function dropOffPoints(int $orderId): array
    {
        return $this->api->fulfillmentDropOffPoints(self::platformId($orderId));
    }

    /**
     * @return list<CourierDay>
     */
    public function courierDays(int $orderId): array
    {
        return array_map(CourierDay::of(...), $this->api->fulfillmentCourierDays(self::platformId($orderId)));
    }

    public function dispatch(int $orderId, DispatchFulfillmentRequestDto $request): string
    {
        return $this->advance($orderId, fn (string $fulfillmentId) => $this->api->fulfillmentDispatch($fulfillmentId, $request));
    }

    public function handOver(int $orderId, string $pickupCode): string
    {
        return $this->advance($orderId, fn (string $fulfillmentId) => $this->api->fulfillmentHandOver(
            $fulfillmentId,
            new HandOverFulfillmentRequestDto(['pickupCode' => $pickupCode]),
        ));
    }

    public function cancel(int $orderId, ?string $reason): string
    {
        return $this->advance($orderId, fn (string $fulfillmentId) => $this->api->fulfillmentCancel(
            $fulfillmentId,
            new CancelFulfillmentRequestDto(['reason' => $reason]),
        ));
    }

    private function advance(int $orderId, callable $action): string
    {
        $fulfillmentId = self::platformId($orderId);

        return self::locked($fulfillmentId, fn () => $this->follow($orderId, $action($fulfillmentId)));
    }

    public function document(string $shipmentId, string $type): StreamInterface
    {
        return (new LogisticsApi($this->client))->document($shipmentId, $type);
    }

    private static function platformId(int $orderId): string
    {
        return self::fulfillmentId($orderId) ?? throw new RuntimeException('Order '.$orderId.' has no OPOTOPO fulfillment');
    }

    private static function fulfillmentOf(string $purchaseId): ?string
    {
        $purchase = PurchaseTable::getByPrimary($purchaseId, ['select' => ['ORDER_ID']])->fetch();

        return $purchase === false ? null : self::fulfillmentId((int) $purchase['ORDER_ID']);
    }

    private static function locked(string $fulfillmentId, callable $work): mixed
    {
        $connection = Application::getConnection();
        if (! $connection->lock(self::LOCK.$fulfillmentId, self::LOCK_WAIT)) {
            throw new RuntimeException('Fulfillment '.$fulfillmentId.' is locked');
        }
        try {
            return $work();
        } finally {
            $connection->unlock(self::LOCK.$fulfillmentId);
        }
    }

    private function create(FulfillmentResponseDto $fulfillment): ?int
    {
        $lines = array_filter($fulfillment['items'], static fn (array $line) => ! isset($line['revokedAt']));
        if ($lines === []) {
            return null;
        }
        $siteId = Settings::get(Settings::SITE);
        $buyerId = Settings::id(Settings::BUYER);
        $order = Order::create($siteId, $buyerId, Currency::PLATFORM);
        self::check($order->setPersonTypeId(Settings::id(Settings::PERSON_TYPE)));
        self::check($order->setField('EXTERNAL_ORDER', self::YES));
        $basket = Basket::create($siteId);
        $basket->setFUserId(Fuser::getIdByUserId($buyerId));
        $purchases = [];
        foreach ($lines as $line) {
            $purchases[$line['id']] = $this->line($basket, $line);
        }
        self::check($order->setBasket($basket));
        $this->receiver($order, $fulfillment);
        $shipments = [];
        foreach ($basket as $item) {
            $shipment = $shipments[(string) $item->getProvider()] ??= $order->getShipmentCollection()->createItem(
                DeliveryManager::getObjectById(EmptyDeliveryService::getEmptyDeliveryServiceId()),
            );
            self::check($shipment->getShipmentItemCollection()->createItem($item)->setQuantity($item->getQuantity()));
        }
        $deliveryPrice = $fulfillment['method'] === DispatchForm::OWN_DELIVERY ? (float) ($fulfillment['deliveryPrice'] ?? 0) : 0.0;
        foreach ($shipments as $shipment) {
            self::check($shipment->setField('DELIVERY_NAME', $fulfillment['tariffCarrierName'] ?? self::method($fulfillment['method'])));
        }
        self::check(reset($shipments)->setFields([
            'CUSTOM_PRICE_DELIVERY' => self::YES,
            'BASE_PRICE_DELIVERY' => $deliveryPrice,
            'PRICE_DELIVERY' => $deliveryPrice,
        ]));
        $payment = $order->getPaymentCollection()->createItem(PaySystemManager::getObjectById(Settings::id(Settings::PAY_SYSTEM)));
        self::check($payment->setField('SUM', $order->getPrice()));
        self::check($payment->setPaid(self::YES));
        foreach ($shipments as $shipment) {
            $shipment->setField('DEDUCTED', self::YES);
        }
        self::transactional(static function () use ($order, $fulfillment, $purchases): void {
            self::check($order->save());
            self::check(OrderTable::add(['ORDER_ID' => $order->getId(), 'FULFILLMENT_ID' => $fulfillment['id'], 'STATUS' => self::PENDING]));
            foreach ($purchases as $purchaseId => $item) {
                self::check(PurchaseTable::add(['PURCHASE_ID' => $purchaseId, 'ORDER_ID' => $order->getId(), 'BASKET_ID' => $item->getId()]));
            }
        });

        return (int) $order->getId();
    }

    private function line(Basket $basket, array $line): BasketItem
    {
        $record = $this->record($line['advertisementId']);
        $productId = $record === null ? 0 : $this->productId($record, $line['variantName'] ?? null);
        $item = $basket->createItem($productId > 0 ? self::PROVIDER_MODULE : '', $productId);
        $price = $line['amount'] / $line['quantity'];
        self::check($item->setFields([
            'NAME' => implode(self::NAME_SEPARATOR, array_filter([$line['title'] ?? $record?->value(ProductRecord::TITLE), $line['variantName'] ?? null])),
            'QUANTITY' => $line['quantity'],
            'CURRENCY' => Currency::PLATFORM,
            'PRICE' => $price,
            'BASE_PRICE' => $price,
            'CUSTOM_PRICE' => self::YES,
        ]));
        if ($productId > 0) {
            self::check($item->setField('PRODUCT_PROVIDER_CLASS', CatalogProvider::class));
        }

        return $item;
    }

    private function record(string $advertisementId): ?ProductRecord
    {
        $key = $this->items->keyOf(Sync::CATALOG, $advertisementId);

        return $key === null ? null : $this->catalog->record((int) $key);
    }

    private function productId(ProductRecord $record, ?string $variant): int
    {
        if ($variant !== null) {
            foreach ($record->value(ProductRecord::VARIANTS) as $offer) {
                if ($offer->value(VariantRecord::NAME) === $variant) {
                    return $offer->id();
                }
            }
        }

        return (int) $record->key();
    }

    private function receiver(Order $order, FulfillmentResponseDto $fulfillment): void
    {
        $properties = $order->getPropertyCollection();
        foreach ([
            [$properties->getPayerName(), $fulfillment['recipientName'] ?? null],
            [$properties->getPhone(), $fulfillment['recipientPhone'] ?? null],
            [$properties->getAddress(), $fulfillment['deliveryAddressLine'] ?? $fulfillment['carrierPointAddressLine'] ?? $fulfillment['pickupAddressLine'] ?? null],
            [$properties->getDeliveryLocationZip(), $fulfillment['deliveryPostalCode'] ?? null],
        ] as [$property, $value]) {
            if ($property !== null && $value !== null) {
                self::check($property->setValue($value));
            }
        }
        self::check($order->setField('USER_DESCRIPTION', $fulfillment['deliveryComment'] ?? ''));
        self::check($order->setField('COMMENTS', implode(self::LINE_SEPARATOR, array_filter([
            self::text('order_number', ['#ID#' => $fulfillment['orderId']]),
            self::method($fulfillment['method']),
            $fulfillment['carrierPointName'] ?? $fulfillment['pickupLocationName'] ?? null,
            $fulfillment['carrierPointCity'] ?? null,
        ]))));
    }

    private function follow(int $orderId, FulfillmentResponseDto $fulfillment): string
    {
        $status = $fulfillment->status;
        if (self::status($orderId) !== $status) {
            $this->apply($orderId, $fulfillment);
        }
        if ($status !== self::CANCELLED) {
            OrderSettlement::settle($orderId, $fulfillment);
        }

        return $status;
    }

    private function apply(int $orderId, FulfillmentResponseDto $fulfillment): void
    {
        $status = $fulfillment->status;
        $order = Order::load($orderId);
        if ($status === self::RECEIVED) {
            self::check($order->setField('STATUS_ID', OrderStatus::getFinalStatus()));
            self::check($order->save());
        } elseif ($status === self::CANCELLED && ! $order->isCanceled()) {
            OrderSettlement::cancel($order, $fulfillment);
        }
        self::check(OrderTable::update($orderId, ['STATUS' => $status]));
    }

    public static function method(string $method): string
    {
        return self::text('method_'.$method);
    }

    public static function statusLabel(string $status): string
    {
        return self::text('status_'.$status) ?: $status;
    }

    private static function text(string $name, ?array $replace = null): string
    {
        Loc::loadMessages(__FILE__);

        return Settings::message($name, $replace);
    }
}
