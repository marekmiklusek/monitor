<?php

declare(strict_types=1);

namespace App\Actions;

use Illuminate\Support\Str;
use App\Dtos\ShoptetInquiryDto;
use Illuminate\Support\Facades\Http;
use App\Dtos\ShoptetInquiryCartItemDto;
use Illuminate\Http\Client\PendingRequest;

final readonly class CreateShoptetInquiryOrder
{
    /**
     * @return array<string, mixed>
     */
    public function execute(ShoptetInquiryDto $shoptetInquiryDto): array
    {
        $items = $this->buildProductItems($shoptetInquiryDto->cart);

        $order = [
            'externalCode' => $shoptetInquiryDto->externalCode ?? 'inquiry-'.Str::uuid()->toString(),
            'email' => $shoptetInquiryDto->email,
            'currency' => ['code' => $shoptetInquiryDto->currency ?? config()->string('shoptet.currency_code')],
            'billingAddress' => $this->buildBillingAddress($shoptetInquiryDto),
            'items' => $items,
        ];

        $phone = $this->normalizePhone($shoptetInquiryDto->phone);

        if ($phone !== null) {
            $order['phone'] = $phone;
        }

        $note = $shoptetInquiryDto->note;

        if ($phone === null && $shoptetInquiryDto->phone !== null) {
            $note = mb_trim(($note ?? '')."\nTelefon: ".$shoptetInquiryDto->phone);
        }

        if ($note !== null) {
            $order['notes'] = ['customerRemark' => $note];
        }

        $statusId = config()->integer('shoptet.inquiry_status_id');

        if ($statusId !== 0) {
            $order['statusId'] = $statusId;
        }

        $vatRate = config()->string('shoptet.default_vat_rate');
        $paymentMethodGuid = config()->string('shoptet.payment_method_guid');

        if ($paymentMethodGuid !== '') {
            $order['paymentMethodGuid'] = $paymentMethodGuid;

            $order['items'][] = [
                'itemType' => 'billing',
                'name' => config()->string('shoptet.payment_name'),
                'vatRate' => $vatRate,
                'unitPriceWithVat' => '0',
            ];
        }

        $shippingGuid = config()->string('shoptet.shipping_guid');

        if ($shippingGuid !== '') {
            $order['shippingGuid'] = $shippingGuid;

            $order['items'][] = [
                'itemType' => 'shipping',
                'name' => config()->string('shoptet.shipping_name'),
                'vatRate' => $vatRate,
                'unitPriceWithVat' => '0',
            ];
        }

        $response = $this->client()
            ->withQueryParameters([
                'suppressEmailSending' => config()->boolean('shoptet.suppress_email_sending') ? 'true' : 'false',
                'suppressDocumentGeneration' => config()->boolean('shoptet.suppress_document_generation') ? 'true' : 'false',
                'suppressStockMovements' => config()->boolean('shoptet.suppress_stock_movements') ? 'true' : 'false',
            ])
            ->post('/api/orders', ['data' => $order])
            ->throw();

        /** @var array<string, mixed> $createdOrder */
        $createdOrder = $response->json('data.order') ?? [];

        return $createdOrder;
    }

    /**
     * @param  list<ShoptetInquiryCartItemDto>  $cart
     * @return array<int, array<string, mixed>>
     */
    private function buildProductItems(array $cart): array
    {
        $items = [];

        foreach ($cart as $shoptetInquiryCartItemDto) {
            $code = $shoptetInquiryCartItemDto->code;
            $variant = $this->fetchVariant($code);

            $fallbackVatRate = $shoptetInquiryCartItemDto->vatRate !== null
                ? number_format($shoptetInquiryCartItemDto->vatRate, 2, '.', '')
                : config()->string('shoptet.default_vat_rate');

            $item = [
                'itemType' => 'product',
                'code' => $code,
                'amount' => number_format($shoptetInquiryCartItemDto->quantity, 3, '.', ''),
                'vatRate' => $variant['vatRate'] ?? $fallbackVatRate,
            ];

            $note = $shoptetInquiryCartItemDto->note;

            if ($note !== null) {
                $item['remark'] = $note;
            }

            $price = $variant['actionPrice'] ?? $variant['price'] ?? null;

            if ($price !== null) {
                $priceField = ($variant['includingVat'] ?? true) ? 'unitPriceWithVat' : 'unitPriceWithoutVat';
                $item[$priceField] = $price;
            } elseif ($shoptetInquiryCartItemDto->unitPriceWithVat !== null) {
                $item['unitPriceWithVat'] = number_format((float) $shoptetInquiryCartItemDto->unitPriceWithVat, 2, '.', '');
            }

            $items[] = $item;
        }

        return $items;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchVariant(string $code): ?array
    {
        $response = $this->client()
            ->get('/api/products/code/'.rawurlencode($code))
            ->throw();

        /** @var array<int, array<string, mixed>> $variants */
        $variants = $response->json('data.variants') ?? [];

        foreach ($variants as $variant) {
            if (($variant['code'] ?? null) === $code) {
                return $variant;
            }
        }

        return $variants[0] ?? null;
    }

    /**
     * @return array<string, string>
     */
    private function buildBillingAddress(ShoptetInquiryDto $shoptetInquiryDto): array
    {
        return [
            'fullName' => $shoptetInquiryDto->name ?? $shoptetInquiryDto->email,
            'street' => $shoptetInquiryDto->street ?? '-',
            'city' => $shoptetInquiryDto->city ?? '-',
            'zip' => $shoptetInquiryDto->zip ?? '-',
            'countryCode' => config()->string('shoptet.country_code'),
        ];
    }

    private function normalizePhone(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $phone = preg_replace('/[\s\-().\/]/', '', $phone) ?? '';

        if (str_starts_with($phone, '00')) {
            $phone = '+'.mb_substr($phone, 2);
        }

        return preg_match('/^\+[0-9]{6,20}$/', $phone) === 1 ? $phone : null;
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl(config()->string('shoptet.base_url'))
            ->withHeaders(['Shoptet-Private-API-Token' => config()->string('shoptet.api_token')])
            ->connectTimeout(5)
            ->timeout(15)
            ->acceptJson();
    }
}
