<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use Throwable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use App\Actions\CreateShoptetInquiryOrder;
use Illuminate\Http\Client\RequestException;
use App\Http\Requests\Api\ShoptetInquiryRequest;

final readonly class ShoptetInquiryController
{
    public function __construct(private CreateShoptetInquiryOrder $createShoptetInquiryOrder)
    {
        // ...
    }

    public function __invoke(ShoptetInquiryRequest $shoptetInquiryRequest): JsonResponse
    {
        $inquiry = $shoptetInquiryRequest->safe()->all();
        $shoptetInquiryDto = $shoptetInquiryRequest->toShoptetInquiryDto();

        if ($shoptetInquiryDto->cart === []) {
            Log::info('Shoptet inquiry skipped, empty cart.', ['payload' => $inquiry]);

            return response()->json(['status' => 'skipped', 'reason' => 'empty-cart']);
        }

        try {
            $order = $this->createShoptetInquiryOrder->execute($shoptetInquiryDto);
        } catch (Throwable $throwable) {
            Log::error('Shoptet inquiry order creation failed.', [
                'message' => $throwable->getMessage(),
                'response' => $throwable instanceof RequestException ? $throwable->response->json() : null,
                'payload' => $inquiry,
            ]);

            return response()->json(['status' => 'error', 'message' => $throwable->getMessage()], 502);
        }

        Log::info('Shoptet inquiry order created.', [
            'order_code' => $order['code'] ?? null,
            'external_code' => $shoptetInquiryDto->externalCode,
        ]);

        return response()->json([
            'status' => 'ok',
            'order_code' => $order['code'] ?? null,
        ], 201);
    }
}
