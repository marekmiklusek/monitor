<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\IngestController;
use App\Http\Middleware\LimitIngestPayloadSize;
use App\Http\Controllers\Api\ShoptetInquiryController;

Route::middleware([LimitIngestPayloadSize::class, 'project.token', 'throttle:ingest'])->group(function (): void {
    Route::post('ingest', IngestController::class)->name('api.ingest');
});

Route::post('shoptet/inquiry/{secret}', ShoptetInquiryController::class)
    ->middleware('throttle:60,1')
    ->name('api.shoptet.inquiry');
