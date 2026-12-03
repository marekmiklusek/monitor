<?php

declare(strict_types=1);

namespace App\Dtos;

final readonly class ShoptetInquiryDto
{
    /**
     * @param  list<ShoptetInquiryCartItemDto>  $cart
     */
    public function __construct(
        public string $email,
        public ?string $name,
        public ?string $phone,
        public ?string $street,
        public ?string $city,
        public ?string $zip,
        public ?string $note,
        public ?string $externalCode,
        public ?string $currency,
        public array $cart,
    ) {
        // ...
    }
}
