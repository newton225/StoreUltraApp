<?php

namespace App\Http\Requests;

use App\Concerns\NormalizesDecimalPrices;
use App\Models\Product;
use App\Models\Shop;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreProductRequest extends FormRequest
{
    use NormalizesDecimalPrices;

    protected function prepareForValidation(): void
    {
        $this->normalizePriceFields(['purchase_price', 'sale_price', 'labor_cost', 'other_cost']);

        $components = $this->input('components');

        if (is_array($components)) {
            foreach ($components as $index => $component) {
                $quantity = is_array($component) ? $this->normalizedQuantity($component['quantity'] ?? null) : null;

                if ($quantity !== null) {
                    $components[$index]['quantity'] = $quantity;
                }
            }

            $this->merge(['components' => $components]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', Rule::unique(Product::class)],
            'unit' => ['required', 'string', 'max:20'],
            'pack_size' => ['sometimes', 'required', 'integer', 'min:1', 'max:100000'],
            'sellable' => ['sometimes', 'boolean'],
            'shop_id' => ['nullable', 'integer', Rule::exists(Shop::class, 'id')],
            // Not asked for a manufactured product (it has components): its price is the sum of theirs.
            'purchase_price' => [Rule::requiredIf(fn (): bool => empty($this->input('components'))), 'nullable', 'numeric', 'decimal:0,2', 'min:0'],
            'labor_cost' => ['nullable', 'numeric', 'decimal:0,2', 'min:0'],
            'other_cost' => ['nullable', 'numeric', 'decimal:0,2', 'min:0'],
            'components' => ['nullable', 'array', 'max:30'],
            'components.*.component_product_id' => ['required', 'integer', 'distinct', Rule::exists(Product::class, 'id')->whereNull('archived_at')],
            'components.*.quantity' => ['required', 'numeric', 'gt:0', 'max:100000', 'decimal:0,6'],
            'sale_price' => ['nullable', 'numeric', 'decimal:0,2', 'min:0'],
            'effective_from' => ['nullable', 'date'],
        ];
    }

    /**
     * One level only: a component is a product bought as it is.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $ids = collect($this->input('components', []))->pluck('component_product_id')->filter();

            if ($ids->isNotEmpty() && Product::query()->whereIn('id', $ids)->whereHas('components')->exists()) {
                $validator->errors()->add('components', __('catalog.components.errors.manufactured'));
            }
        }];
    }
}
