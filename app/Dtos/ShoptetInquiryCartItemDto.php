<?php

declare(strict_types=1);

namespace App\Dtos;

final readonly class ShoptetInquiryCartItemDto
{
    public function __construct(
        public string $code,
        public float $quantity,
        public ?string $note,
        public ?float $vatRate,
        public ?string $unitPriceWithVat,
    ) {
        // ...
    }
}
