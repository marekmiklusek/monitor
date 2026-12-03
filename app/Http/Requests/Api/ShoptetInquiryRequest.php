<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use App\Dtos\ShoptetInquiryDto;
use Illuminate\Support\Facades\Log;
use App\Dtos\ShoptetInquiryCartItemDto;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Contracts\Validation\ValidationRule;

final class ShoptetInquiryRequest extends FormRequest
{
    public function authorize(): bool
    {
        $secret = config()->string('shoptet.webhook_secret');
        $provided = (string) $this->route('secret');
        $authorized = $secret !== '' && hash_equals($secret, $provided);

        if (! $authorized) {
            Log::warning('Shoptet inquiry webhook rejected, invalid secret.', ['provided' => $provided]);
        }

        return $authorized;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'min:3', 'max:100'],
            'name' => ['nullable', 'string', 'min:1', 'max:255'],
            'phone' => ['nullable', 'string', 'min:1', 'max:40'],
            'street' => ['nullable', 'string', 'min:1', 'max:255'],
            'city' => ['nullable', 'string', 'min:1', 'max:255'],
            'zip' => ['nullable', 'string', 'min:1', 'max:16'],
            'note' => ['nullable', 'string', 'min:1', 'max:10000'],
            'external_code' => ['nullable', 'string', 'min:1', 'max:255'],
            'currency' => ['nullable', 'string', 'size:3'],
            'cart' => ['sometimes', 'array', 'min:0', 'max:100'],
            'cart.*.code' => ['required', 'string', 'min:1', 'max:64'],
            'cart.*.quantity' => ['nullable', 'numeric', 'min:0.001', 'max:10000'],
            'cart.*.note' => ['nullable', 'string', 'min:1', 'max:1000'],
            'cart.*.vat_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'cart.*.unit_price_with_vat' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
        ];
    }

    public function failedValidation(Validator $validator): void
    {
        Log::warning('Shoptet inquiry validation failed.', [
            'errors' => $validator->errors()->toArray(),
            'input' => $this->all(),
        ]);

        parent::failedValidation($validator);
    }

    public function prepareForValidation(): void
    {
        Log::info('Shoptet inquiry webhook received.', ['payload' => $this->all()]);

        if (is_array($this->input('message'))) {
            $this->mergeFromFields($this->formeoFieldValues());

            return;
        }

        if ($this->has('abstore_kosik_json')) {
            $this->mergeFromFields($this->flatFieldValues());

            return;
        }

        $cart = $this->input('cart');

        if (is_string($cart)) {
            $this->merge(['cart' => $this->parseCartString($cart)]);
        }
    }

    public function toShoptetInquiryDto(): ShoptetInquiryDto
    {
        return new ShoptetInquiryDto(
            email: $this->safe()->string('email')->toString(),
            name: $this->optionalString('name'),
            phone: $this->optionalString('phone'),
            street: $this->optionalString('street'),
            city: $this->optionalString('city'),
            zip: $this->optionalString('zip'),
            note: $this->optionalString('note'),
            externalCode: $this->optionalString('external_code'),
            currency: $this->optionalString('currency'),
            cart: $this->shoptetInquiryCartItemDtos(),
        );
    }

    private function optionalString(string $key): ?string
    {
        $validatedInput = $this->safe();

        return $validatedInput->filled($key) ? $validatedInput->string($key)->toString() : null;
    }

    /**
     * @return list<ShoptetInquiryCartItemDto>
     */
    private function shoptetInquiryCartItemDtos(): array
    {
        $shoptetInquiryCartItemDtos = [];

        $cart = $this->safe()->array('cart');

        foreach (array_keys($cart) as $index) {
            $row = Arr::array($cart, $index);

            $quantity = $row['quantity'] ?? null;
            $note = $row['note'] ?? null;
            $vatRate = $row['vat_rate'] ?? null;
            $unitPriceWithVat = $row['unit_price_with_vat'] ?? null;

            $shoptetInquiryCartItemDtos[] = new ShoptetInquiryCartItemDto(
                code: Arr::string($row, 'code'),
                quantity: is_numeric($quantity) ? (float) $quantity : 1.0,
                note: is_string($note) ? $note : null,
                vatRate: is_numeric($vatRate) ? (float) $vatRate : null,
                unitPriceWithVat: is_numeric($unitPriceWithVat) ? (string) $unitPriceWithVat : null,
            );
        }

        return $shoptetInquiryCartItemDtos;
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function mergeFromFields(array $fields): void
    {
        $cartValue = html_entity_decode($fields['abstore_kosik_json'] ?? '', ENT_QUOTES | ENT_HTML5);

        /** @var array<string, mixed>|null $cartJson */
        $cartJson = json_decode($cartValue, true);

        if (! is_array($cartJson)) {
            $cartJson = null;
        }

        $merge = array_filter([
            'email' => $this->firstField($fields, ['e-mail', 'email', '_user_email', 'mail']),
            'name' => $this->firstField($fields, ['jmeno', '_user_full_name', 'name']),
            'phone' => $this->firstField($fields, ['telefon', 'phone', 'tel']),
            'street' => $this->firstField($fields, ['ulice', 'adresa', 'street']),
            'city' => $this->firstField($fields, ['mesto', 'obec', 'city']),
            'zip' => $this->firstField($fields, ['psc', 'zip']),
            'note' => $this->firstField($fields, ['zprava', 'poznamka', 'komentar', 'vzkaz']),
            'external_code' => $cartJson['cartId'] ?? null,
            'currency' => $cartJson['currency'] ?? null,
        ], static fn (mixed $value): bool => $value !== null);

        $this->merge($merge + ['cart' => $this->cartRows($cartJson['items'] ?? [])]);
    }

    /**
     * @return array<string, string>
     */
    private function formeoFieldValues(): array
    {
        $fields = [];

        /** @var array<int|string, mixed> $message */
        $message = $this->input('message');

        foreach ($message as $key => $entry) {
            $label = (string) $key;
            $value = $entry;

            if (is_array($entry)) {
                $labelName = Arr::get($entry, 'label.labelName');

                if (is_scalar($labelName)) {
                    $label = (string) $labelName;
                }

                $value = $entry['value'] ?? null;
            }

            if (is_array($value)) {
                $value = implode(', ', array_map(strval(...), array_filter(Arr::flatten($value), is_scalar(...))));
            }

            if (! is_scalar($value)) {
                continue;
            }

            $fields[$this->normalizeLabel($label)] = (string) $value;
        }

        return $fields;
    }

    /**
     * @return array<string, string>
     */
    private function flatFieldValues(): array
    {
        $fields = [];

        foreach ($this->all() as $key => $value) {
            if (! is_scalar($value)) {
                continue;
            }

            $fields[$this->normalizeLabel((string) $key)] = (string) $value;
        }

        return $fields;
    }

    private function normalizeLabel(string $label): string
    {
        return mb_strtolower(Str::ascii(mb_trim($label)));
    }

    /**
     * @param  array<string, string>  $fields
     * @param  array<int, string>  $needles
     */
    private function firstField(array $fields, array $needles): ?string
    {
        foreach ($needles as $needle) {
            foreach ($fields as $label => $value) {
                if ($value !== '' && str_contains($label, $needle)) {
                    return $value;
                }
            }
        }

        return null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function cartRows(mixed $items): array
    {
        $rows = [];

        if (! is_array($items)) {
            return $rows;
        }

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $code = $item['code'] ?? null;

            if (! is_scalar($code)) {
                continue;
            }

            $rows[] = array_filter([
                'code' => (string) $code,
                'quantity' => $item['quantity'] ?? 1,
                'note' => $item['note'] ?? null,
                'vat_rate' => $item['vatRate'] ?? null,
                'unit_price_with_vat' => $item['unitPriceWithVat'] ?? null,
            ], static fn (mixed $value): bool => $value !== null);
        }

        return $rows;
    }

    /**
     * @return array<mixed>
     */
    private function parseCartString(string $cart): array
    {
        $decoded = json_decode($cart, true);

        if (is_array($decoded)) {
            return $decoded;
        }

        $rows = [];

        foreach (preg_split('/[,;\n]+/', $cart) ?: [] as $entry) {
            $entry = mb_trim($entry);

            if ($entry === '') {
                continue;
            }

            [$code, $quantity] = array_pad(preg_split('/[:=x]/', $entry, 2) ?: [], 2, '1');

            $code = mb_trim($code);

            if ($code === '') {
                continue;
            }

            $rows[] = ['code' => $code, 'quantity' => (float) mb_trim($quantity)];
        }

        return $rows;
    }
}
