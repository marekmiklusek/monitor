<?php

declare(strict_types=1);

namespace App\Actions;

use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\PendingRequest;

final readonly class CreateShoptetInquiryOrder
{
    /**
     * @param array{
     *     email: string,
     *     name?: string|null,
     *     phone?: string|null,
     *     street?: string|null,
     *     city?: string|null,
     *     zip?: string|null,
     *     note?: string|null,
     *     external_code?: string|null,
     *     currency?: string|null,
     *     cart: array<int, array{code: string, quantity?: float|int|string|null, note?: string|null, vat_rate?: float|int|string|null, unit_price_with_vat?: float|int|string|null}>
     * } $inquiry
     * @return array<string, mixed>
     */
    public function execute(array $inquiry): array
    {
        $items = $this->buildProductItems($inquiry['cart']);

        $order = [
            'externalCode' => $inquiry['external_code'] ?? 'inquiry-'.Str::uuid()->toString(),
            'email' => $inquiry['email'],
            'currency' => ['code' => $inquiry['currency'] ?? config()->string('shoptet.currency_code')],
            'billingAddress' => $this->buildBillingAddress($inquiry),
            'items' => $items,
        ];

        $phone = $this->normalizePhone($inquiry['phone'] ?? null);

        if ($phone !== null) {
            $order['phone'] = $phone;
        }

        $note = $inquiry['note'] ?? null;

        if ($phone === null && ($inquiry['phone'] ?? null) !== null) {
            $note = mb_trim(($note ?? '')."\nTelefon: ".$inquiry['phone']);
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
     * @param  array<int, array{code: string, quantity?: float|int|string|null, note?: string|null, vat_rate?: float|int|string|null, unit_price_with_vat?: float|int|string|null}>  $cart
     * @return array<int, array<string, mixed>>
     */
    private function buildProductItems(array $cart): array
    {
        $items = [];

        foreach ($cart as $row) {
            $code = $row['code'];
            $variant = $this->fetchVariant($code);

            $fallbackVatRate = isset($row['vat_rate'])
                ? number_format((float) $row['vat_rate'], 2, '.', '')
                : config()->string('shoptet.default_vat_rate');

            $item = [
                'itemType' => 'product',
                'code' => $code,
                'amount' => number_format((float) ($row['quantity'] ?? 1), 3, '.', ''),
                'vatRate' => $variant['vatRate'] ?? $fallbackVatRate,
            ];

            $note = $row['note'] ?? null;

            if ($note !== null) {
                $item['remark'] = $note;
            }

            $price = $variant['actionPrice'] ?? $variant['price'] ?? null;

            if ($price !== null) {
                $priceField = ($variant['includingVat'] ?? true) ? 'unitPriceWithVat' : 'unitPriceWithoutVat';
                $item[$priceField] = $price;
            } elseif (isset($row['unit_price_with_vat'])) {
                $item['unitPriceWithVat'] = number_format((float) $row['unit_price_with_vat'], 2, '.', '');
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
     * @param  array<string, mixed>  $inquiry
     * @return array<string, string>
     */
    private function buildBillingAddress(array $inquiry): array
    {
        $address = ['fullName' => (string) ($inquiry['name'] ?? $inquiry['email'])];

        foreach (['street' => 'street', 'city' => 'city', 'zip' => 'zip'] as $input => $field) {
            $address[$field] = (string) ($inquiry[$input] ?? '-');
        }

        $address['countryCode'] = config()->string('shoptet.country_code');

        return $address;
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
