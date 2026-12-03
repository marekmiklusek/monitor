<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config()->set('shoptet.api_token', 'test-token');
    config()->set('shoptet.base_url', 'https://api.myshoptet.com');
    config()->set('shoptet.webhook_secret', 'test-secret');
    config()->set('shoptet.shipping_guid', 'shipping-guid');
    config()->set('shoptet.payment_method_guid', 'payment-guid');
    config()->set('shoptet.inquiry_status_id', 5);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function inquiryPayload(array $overrides = []): array
{
    return array_merge([
        'email' => 'jan@example.com',
        'name' => 'Jan Novák',
        'phone' => '+420777111222',
        'street' => 'Rovná 5',
        'city' => 'Praha',
        'zip' => '12300',
        'note' => 'Prosím o nabídku.',
        'external_code' => 'form-123',
        'cart' => [
            ['code' => '44', 'quantity' => 2],
        ],
    ], $overrides);
}

function fakeShoptet(): void
{
    Http::fake([
        'api.myshoptet.com/api/products/code/*' => Http::response([
            'data' => [
                'name' => 'Kancelářská židle',
                'variants' => [
                    ['code' => '44', 'price' => '555.00', 'includingVat' => true, 'vatRate' => '21.00'],
                ],
            ],
        ]),
        'api.myshoptet.com/api/orders*' => Http::response([
            'data' => ['order' => ['code' => '2026000123']],
        ], 201),
    ]);
}

it('creates an inquiry order in shoptet', function (): void {
    fakeShoptet();

    $response = $this->postJson('/api/shoptet/inquiry/test-secret', inquiryPayload());

    $response->assertCreated()->assertJson(['status' => 'ok', 'order_code' => '2026000123']);

    Http::assertSent(function (Request $request): bool {
        if (! str_contains($request->url(), '/api/orders')) {
            return false;
        }

        $order = Arr::array($request->data(), 'data');

        expect($request->header('Shoptet-Private-API-Token'))->toBe(['test-token'])
            ->and($request->url())->toContain('suppressEmailSending=true')
            ->and($request->url())->toContain('suppressStockMovements=true')
            ->and($request->url())->toContain('suppressDocumentGeneration=true')
            ->and($order['externalCode'])->toBe('form-123')
            ->and($order['email'])->toBe('jan@example.com')
            ->and($order['phone'])->toBe('+420777111222')
            ->and($order['statusId'])->toBe(5)
            ->and($order['paymentMethodGuid'])->toBe('payment-guid')
            ->and($order['shippingGuid'])->toBe('shipping-guid')
            ->and($order['notes'])->toBe(['customerRemark' => 'Prosím o nabídku.'])
            ->and($order['billingAddress'])->toBe([
                'fullName' => 'Jan Novák',
                'street' => 'Rovná 5',
                'city' => 'Praha',
                'zip' => '12300',
                'countryCode' => 'CZ',
            ])
            ->and($order['items'])->toBe([
                [
                    'itemType' => 'product',
                    'code' => '44',
                    'amount' => '2.000',
                    'vatRate' => '21.00',
                    'unitPriceWithVat' => '555.00',
                ],
                [
                    'itemType' => 'billing',
                    'name' => 'Poptávka',
                    'vatRate' => '21.00',
                    'unitPriceWithVat' => '0',
                ],
                [
                    'itemType' => 'shipping',
                    'name' => 'Poptávka',
                    'vatRate' => '21.00',
                    'unitPriceWithVat' => '0',
                ],
            ]);

        return true;
    });
});

it('parses a string cart', function (): void {
    fakeShoptet();

    $payload = inquiryPayload(['cart' => ',44:2, :3 , 55=1']);

    $this->postJson('/api/shoptet/inquiry/test-secret', $payload)->assertCreated();

    Http::assertSent(function (Request $request): bool {
        if (! str_contains($request->url(), '/api/orders')) {
            return false;
        }

        $items = collect(Arr::array($request->data(), 'data.items'))->where('itemType', 'product')->values();

        expect($items->pluck('code')->all())->toBe(['44', '55'])
            ->and($items->pluck('amount')->all())->toBe(['2.000', '1.000']);

        return true;
    });
});

it('parses a json string cart', function (): void {
    fakeShoptet();

    $payload = inquiryPayload([
        'cart' => json_encode([['code' => '44', 'quantity' => 3]]),
        'phone' => '00420 777-111.222',
    ]);

    $this->postJson('/api/shoptet/inquiry/test-secret', $payload)->assertCreated();

    Http::assertSent(function (Request $request): bool {
        if (! str_contains($request->url(), '/api/orders')) {
            return false;
        }

        $order = Arr::array($request->data(), 'data');
        $items = collect(Arr::array($order, 'items'))->where('itemType', 'product')->values();

        expect($items->pluck('amount')->all())->toBe(['3.000'])
            ->and($order['phone'])->toBe('+420777111222');

        return true;
    });
});

it('omits optional fields and generates an external code', function (): void {
    fakeShoptet();

    $payload = [
        'email' => 'jan@example.com',
        'cart' => [['code' => '44']],
    ];

    $this->postJson('/api/shoptet/inquiry/test-secret', $payload)->assertCreated();

    Http::assertSent(function (Request $request): bool {
        if (! str_contains($request->url(), '/api/orders')) {
            return false;
        }

        $order = Arr::array($request->data(), 'data');

        expect($order['externalCode'])->toStartWith('inquiry-')
            ->and($order['billingAddress'])->toBe([
                'fullName' => 'jan@example.com',
                'street' => '-',
                'city' => '-',
                'zip' => '-',
                'countryCode' => 'CZ',
            ])
            ->and($order)->not->toHaveKeys(['phone', 'notes']);

        return true;
    });
});

it('falls back to the first variant and default vat rate', function (): void {
    Http::fake([
        'api.myshoptet.com/api/products/code/*' => Http::response([
            'data' => [
                'variants' => [
                    ['code' => 'other', 'price' => '100.00', 'includingVat' => false],
                ],
            ],
        ]),
        'api.myshoptet.com/api/orders*' => Http::response([
            'data' => ['order' => ['code' => '2026000124']],
        ], 201),
    ]);

    $this->postJson('/api/shoptet/inquiry/test-secret', inquiryPayload())->assertCreated();

    Http::assertSent(function (Request $request): bool {
        if (! str_contains($request->url(), '/api/orders')) {
            return false;
        }

        $item = Arr::array($request->data(), 'data.items.0');

        expect($item['vatRate'])->toBe('21.00')
            ->and($item['unitPriceWithoutVat'])->toBe('100.00');

        return true;
    });
});

it('creates an order without an item price when the product has no variants', function (): void {
    Http::fake([
        'api.myshoptet.com/api/products/code/*' => Http::response(['data' => ['variants' => []]]),
        'api.myshoptet.com/api/orders*' => Http::response([
            'data' => ['order' => ['code' => '2026000125']],
        ], 201),
    ]);

    $this->postJson('/api/shoptet/inquiry/test-secret', inquiryPayload())->assertCreated();

    Http::assertSent(function (Request $request): bool {
        if (! str_contains($request->url(), '/api/orders')) {
            return false;
        }

        $item = Arr::array($request->data(), 'data.items.0');

        expect($item)->not->toHaveKeys(['unitPriceWithVat', 'unitPriceWithoutVat']);

        return true;
    });
});

it('omits shipping, payment and status when not configured', function (): void {
    config()->set('shoptet.shipping_guid', '');
    config()->set('shoptet.payment_method_guid', '');
    config()->set('shoptet.inquiry_status_id', 0);

    fakeShoptet();

    $this->postJson('/api/shoptet/inquiry/test-secret', inquiryPayload())->assertCreated();

    Http::assertSent(function (Request $request): bool {
        if (! str_contains($request->url(), '/api/orders')) {
            return false;
        }

        $order = Arr::array($request->data(), 'data');

        expect($order)->not->toHaveKeys(['shippingGuid', 'paymentMethodGuid', 'statusId'])
            ->and(collect(Arr::array($order, 'items'))->pluck('itemType')->all())->toBe(['product']);

        return true;
    });
});

it('creates an order from a flat addon webhook payload', function (): void {
    fakeShoptet();

    $cartJson = json_encode([
        'cartId' => '84c6fa645450e4af8bd34684acd53b9f',
        'projectId' => 778042,
        'currency' => 'CZK',
        'url' => 'https://778042.myshoptet.com/kosik/',
        'itemsCount' => 2,
        'items' => [
            [
                'code' => '900784.00',
                'quantity' => 1,
                'name' => 'AKCE - kovová kartotéka KAR 62 C',
                'unitPriceWithVat' => 4827.9,
                'unitPriceWithoutVat' => 3990,
                'vatRate' => 21,
                'note' => 'barva zásuvek/dveří: žlutá',
                'params' => [['name' => 'barva zásuvek/dveří', 'value' => 'žlutá']],
            ],
            [
                'code' => '900787.00',
                'quantity' => 1,
                'name' => 'KOVOS kovová kartotéka KAR 62 D7',
                'unitPriceWithVat' => 21224.61,
                'unitPriceWithoutVat' => 17541,
                'vatRate' => 21,
                'note' => 'barva zásuvek/dveří: modrá',
                'params' => [['name' => 'barva zásuvek/dveří', 'value' => 'modrá']],
            ],
        ],
        'goodsTotal' => ['withoutVat' => 21531, 'vat' => 4521.51, 'withVat' => 26052.51],
        'coupon' => null,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    $payload = [
        'id' => 48256,
        'subject' => 'Předmět',
        'message' => 'Jméno: TEST',
        'abstore_kosik_json' => str_replace('"', '&quot;', $cartJson),
        'abstore_kosik_prehled' => '1. AKCE - kovová kartotéka…',
        'Jméno a Příjmení' => 'TEST',
        'Telefonní číslo' => '0915435268',
        'E-mail' => 'marek@webotvurci.cz',
        'Poznámka k poptávce' => 'TEST note',
        'Souhlas' => 'on',
        '_url' => 'https://778042.myshoptet.com/kosik/',
        '_title' => 'Nákupní košík - ABSTORE',
        '_user_email' => null,
        '_user_full_name' => null,
        '_time' => '10:36:35',
        '_date' => '02-09-2026',
    ];

    $this->postJson('/api/shoptet/inquiry/test-secret', $payload)
        ->assertCreated()
        ->assertJson(['status' => 'ok', 'order_code' => '2026000123']);

    Http::assertSent(function (Request $request): bool {
        if (! str_contains($request->url(), '/api/orders')) {
            return false;
        }

        $order = Arr::array($request->data(), 'data');
        $products = collect(Arr::array($order, 'items'))->where('itemType', 'product')->values();

        expect($order['externalCode'])->toBe('84c6fa645450e4af8bd34684acd53b9f')
            ->and($order['email'])->toBe('marek@webotvurci.cz')
            ->and($order)->not->toHaveKey('phone')
            ->and($order['currency'])->toBe(['code' => 'CZK'])
            ->and($order['notes'])->toBe(['customerRemark' => "TEST note\nTelefon: 0915435268"])
            ->and(Arr::get($order, 'billingAddress.fullName'))->toBe('TEST')
            ->and($products->pluck('code')->all())->toBe(['900784.00', '900787.00'])
            ->and($products->pluck('remark')->all())->toBe(['barva zásuvek/dveří: žlutá', 'barva zásuvek/dveří: modrá']);

        return true;
    });
});

it('rejects an invalid secret', function (): void {
    $this->postJson('/api/shoptet/inquiry/wrong-secret', inquiryPayload())->assertForbidden();
});

it('rejects requests when no secret is configured', function (): void {
    config()->set('shoptet.webhook_secret', '');

    $this->postJson('/api/shoptet/inquiry/', inquiryPayload())->assertNotFound();

    $this->postJson('/api/shoptet/inquiry/anything', inquiryPayload())->assertForbidden();
});

it('rejects an invalid payload', function (): void {
    $this->postJson('/api/shoptet/inquiry/test-secret', ['email' => 'not-an-email'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);
});

it('skips the order when the cart is missing or empty', function (): void {
    Http::fake();

    $this->postJson('/api/shoptet/inquiry/test-secret', ['email' => 'jan@example.com'])
        ->assertOk()
        ->assertJson(['status' => 'skipped', 'reason' => 'empty-cart']);

    $this->postJson('/api/shoptet/inquiry/test-secret', inquiryPayload(['cart' => []]))
        ->assertOk()
        ->assertJson(['status' => 'skipped', 'reason' => 'empty-cart']);

    Http::assertNothingSent();
});

/**
 * @param  array<string, mixed>|null  $cart
 * @param  array<string, mixed>|null  $message
 * @return array<string, mixed>
 */
function formeoPayload(?array $cart = null, ?array $message = null): array
{
    $cart ??= [
        'cartId' => 'a94b448a31d7ab72a719d1b76a99ffd9',
        'projectId' => 778042,
        'currency' => 'CZK',
        'itemsCount' => 1,
        'items' => [
            [
                'code' => '44',
                'quantity' => 2,
                'name' => 'Kovová kartotéka',
                'unitPriceWithVat' => 4827.9,
                'unitPriceWithoutVat' => 3990,
                'vatRate' => 21,
                'note' => 'barva zásuvek: žlutá',
                'params' => [['name' => 'barva zásuvek', 'value' => 'žlutá']],
            ],
        ],
        'goodsTotal' => ['withoutVat' => 3990, 'vat' => 837.9, 'withVat' => 4827.9],
        'coupon' => null,
    ];

    $message ??= [
        'f-11111111' => ['value' => 'Jan Novák', 'label' => ['labelName' => 'Jméno a příjmení']],
        'f-22222222' => ['value' => 'jan@example.com', 'label' => ['labelName' => 'E-mail']],
        'f-33333333' => ['value' => '+420777111222', 'label' => ['labelName' => 'Telefon']],
        'f-44444444' => ['value' => 'Prosím o nabídku.', 'label' => ['labelName' => 'Zpráva']],
        '_user_email' => ['value' => 'logged@example.com'],
        '_user_full_name' => ['value' => 'Logged User'],
        '_url' => 'https://778042.myshoptet.com/kosik/',
        '_title' => ['value' => ['nested', ['deep']]],
        'f-55555555' => ['label' => ['labelName' => 'bez hodnoty']],
    ];

    $message['f-99999999'] = ['value' => json_encode($cart), 'label' => ['labelName' => 'abstore_kosik_json']];

    return ['message' => $message];
}

it('creates an order from a formeo webhook payload', function (): void {
    fakeShoptet();

    $this->postJson('/api/shoptet/inquiry/test-secret', formeoPayload())
        ->assertCreated()
        ->assertJson(['status' => 'ok', 'order_code' => '2026000123']);

    Http::assertSent(function (Request $request): bool {
        if (! str_contains($request->url(), '/api/orders')) {
            return false;
        }

        $order = Arr::array($request->data(), 'data');

        expect($order['externalCode'])->toBe('a94b448a31d7ab72a719d1b76a99ffd9')
            ->and($order['email'])->toBe('jan@example.com')
            ->and($order['phone'])->toBe('+420777111222')
            ->and($order['currency'])->toBe(['code' => 'CZK'])
            ->and($order['notes'])->toBe(['customerRemark' => 'Prosím o nabídku.'])
            ->and(Arr::get($order, 'billingAddress.fullName'))->toBe('Jan Novák')
            ->and(Arr::get($order, 'items.0.code'))->toBe('44')
            ->and(Arr::get($order, 'items.0.amount'))->toBe('2.000')
            ->and(Arr::get($order, 'items.0.remark'))->toBe('barva zásuvek: žlutá')
            ->and(Arr::get($order, 'items.0.unitPriceWithVat'))->toBe('555.00');

        return true;
    });
});

it('falls back to the addon user fields when the form has no contact fields', function (): void {
    fakeShoptet();

    $payload = formeoPayload(message: [
        '_user_email' => ['value' => 'logged@example.com'],
        '_user_full_name' => ['value' => 'Logged User'],
    ]);

    $this->postJson('/api/shoptet/inquiry/test-secret', $payload)->assertCreated();

    Http::assertSent(function (Request $request): bool {
        if (! str_contains($request->url(), '/api/orders')) {
            return false;
        }

        $order = Arr::array($request->data(), 'data');

        expect($order['email'])->toBe('logged@example.com')
            ->and(Arr::get($order, 'billingAddress.fullName'))->toBe('Logged User');

        return true;
    });
});

it('uses cart prices and vat as a fallback when the product lookup has none', function (): void {
    Http::fake([
        'api.myshoptet.com/api/products/code/*' => Http::response(['data' => ['variants' => []]]),
        'api.myshoptet.com/api/orders*' => Http::response([
            'data' => ['order' => ['code' => '2026000126']],
        ], 201),
    ]);

    $this->postJson('/api/shoptet/inquiry/test-secret', formeoPayload())->assertCreated();

    Http::assertSent(function (Request $request): bool {
        if (! str_contains($request->url(), '/api/orders')) {
            return false;
        }

        $item = Arr::array($request->data(), 'data.items.0');

        expect($item['vatRate'])->toBe('21.00')
            ->and($item['unitPriceWithVat'])->toBe('4827.90');

        return true;
    });
});

it('skips a formeo payload with an empty cart', function (): void {
    Http::fake();

    $payload = formeoPayload(cart: [
        'cartId' => 'empty',
        'currency' => 'CZK',
        'items' => [],
        'goodsTotal' => null,
    ]);

    $this->postJson('/api/shoptet/inquiry/test-secret', $payload)
        ->assertOk()
        ->assertJson(['status' => 'skipped', 'reason' => 'empty-cart']);

    Http::assertNothingSent();
});

it('skips a formeo payload with an invalid cart json', function (): void {
    Http::fake();

    $message = Arr::array(formeoPayload(), 'message');

    foreach (['not-json', json_encode(['items' => 'nope']), json_encode(['items' => [['quantity' => 1], 'no-array']])] as $cartValue) {
        Arr::set($message, 'f-99999999.value', $cartValue);

        $this->postJson('/api/shoptet/inquiry/test-secret', ['message' => $message])
            ->assertOk()
            ->assertJson(['status' => 'skipped', 'reason' => 'empty-cart']);
    }

    Http::assertNothingSent();
});

it('returns 502 when shoptet rejects the order', function (): void {
    Http::fake([
        'api.myshoptet.com/api/products/code/*' => Http::response([
            'data' => [
                'variants' => [
                    ['code' => '44', 'price' => '555.00', 'includingVat' => true, 'vatRate' => '21.00'],
                ],
            ],
        ]),
        'api.myshoptet.com/api/orders*' => Http::response(['errors' => [['errorCode' => 'validation-failed']]], 422),
    ]);

    $this->postJson('/api/shoptet/inquiry/test-secret', inquiryPayload())
        ->assertStatus(502)
        ->assertJson(['status' => 'error']);
});
