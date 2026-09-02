<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Private API Token
    |--------------------------------------------------------------------------
    |
    | Shoptet private API token created in the e-shop administration. Sent as
    | the Shoptet-Private-API-Token header with every request.
    |
    */

    'api_token' => (string) env('ABSTORE_API_TOKEN', ''),

    /*
    |--------------------------------------------------------------------------
    | API Base URL
    |--------------------------------------------------------------------------
    */

    'base_url' => (string) env('SHOPTET_BASE_URL', 'https://api.myshoptet.com'),

    /*
    |--------------------------------------------------------------------------
    | Webhook Secret
    |--------------------------------------------------------------------------
    |
    | Shared secret placed in the webhook URL path. The form add-on cannot
    | sign requests, so the secret in the URL is the only authentication.
    |
    */

    'webhook_secret' => (string) env('SHOPTET_WEBHOOK_SECRET', ''),

    /*
    |--------------------------------------------------------------------------
    | Inquiry Order Mapping
    |--------------------------------------------------------------------------
    |
    | Guids of the "Poptávka" shipping and payment methods, the id of the
    | "Poptávka" order status and the names used for the billing and shipping
    | order items. Guids and status id come from the e-shop administration
    | once the client configures them; empty values are omitted from the
    | created order.
    |
    */

    'shipping_guid' => (string) env('SHOPTET_SHIPPING_GUID', ''),

    'payment_method_guid' => (string) env('SHOPTET_PAYMENT_METHOD_GUID', ''),

    'shipping_name' => (string) env('SHOPTET_SHIPPING_NAME', 'Poptávka'),

    'payment_name' => (string) env('SHOPTET_PAYMENT_NAME', 'Poptávka'),

    'inquiry_status_id' => (int) env('SHOPTET_INQUIRY_STATUS_ID', 0),

    /*
    |--------------------------------------------------------------------------
    | Order Defaults
    |--------------------------------------------------------------------------
    */

    'currency_code' => (string) env('SHOPTET_CURRENCY_CODE', 'CZK'),

    'country_code' => (string) env('SHOPTET_COUNTRY_CODE', 'CZ'),

    'default_vat_rate' => (string) env('SHOPTET_DEFAULT_VAT_RATE', '21.00'),

    /*
    |--------------------------------------------------------------------------
    | Suppress Flags
    |--------------------------------------------------------------------------
    |
    | Inquiry orders must not send Shoptet confirmation e-mails, generate
    | documents or move stock.
    |
    */

    'suppress_email_sending' => (bool) env('SHOPTET_SUPPRESS_EMAIL_SENDING', true),

    'suppress_document_generation' => (bool) env('SHOPTET_SUPPRESS_DOCUMENT_GENERATION', true),

    'suppress_stock_movements' => (bool) env('SHOPTET_SUPPRESS_STOCK_MOVEMENTS', true),

];
