<?php

namespace Masstech\Opotopo\Catalog;

use Masstech\Opotopo\Vendor\Opotopo\SellerApi\Catalog\ItemRecord;
use Masstech\Opotopo\Vendor\Opotopo\SellerApi\Files\FileSource;

final class VariantRecord implements ItemRecord
{
    public const NAME = 'name';

    public const PRICE = 'price';

    public const QUANTITY = 'quantity';

    public const STOCK_TRACKED = 'stock_tracked';

    public const ATTRIBUTES = 'attributes';

    public const IMAGE = 'image';

    private const VALUE_SEPARATOR = ', ';

    public function __construct(
        private readonly Page $page,
        private readonly array $offer,
        private readonly float $price,
    ) {}

    public function id(): int
    {
        return (int) $this->offer['ID'];
    }

    public function key(): string
    {
        return (string) $this->id();
    }

    public function value(string $path): mixed
    {
        return match ($path) {
            self::NAME => $this->name(),
            self::PRICE => $this->price,
            self::QUANTITY => $this->quantity(),
            self::STOCK_TRACKED => $this->quantity() === null ? false : null,
            self::ATTRIBUTES => $this->attributes(),
            self::IMAGE => $this->page->media($this->offer['DETAIL_PICTURE']),
            default => null,
        };
    }

    public function file(mixed $entry): FileSource
    {
        return Media::file((string) $entry);
    }

    private function quantity(): ?float
    {
        return ProductRecord::available($this->page->product($this->id()));
    }

    private function name(): string
    {
        $attributes = $this->attributes();

        return $attributes === [] ? $this->offer['NAME'] : implode(self::VALUE_SEPARATOR, $attributes);
    }

    /**
     * @return array<string, string>
     */
    private function attributes(): array
    {
        $attributes = [];
        foreach ($this->page->scope->offerTreeIds as $propertyId) {
            $property = $this->offer['PROPERTIES'][$propertyId] ?? null;
            $texts = Values::texts($this->offer, $property);
            if ($texts !== []) {
                $attributes[$property['NAME']] = implode(self::VALUE_SEPARATOR, $texts);
            }
        }

        return $attributes;
    }
}
