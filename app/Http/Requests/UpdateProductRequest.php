<?php

namespace App\Http\Requests;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\CurrentClub;
use App\Services\ProductImages;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Product details in the warehouse. Stock is not here: it changes only through stock movements. */
class UpdateProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $clubId = app(CurrentClub::class)->id();
        $product = $this->route('product');

        return [
            'sku' => ['required', 'string', 'max:100', Rule::unique((new Product)->getTable(), 'sku')->where('club_id', $clubId)->ignore($product instanceof Product ? $product->getKey() : null)],
            'name' => ['required', 'string', 'max:150'],
            'product_category_id' => ['required', 'integer', Rule::exists((new ProductCategory)->getTable(), 'id')->where('club_id', $clubId)],
            'price' => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
            'image' => ProductImages::RULES,
            'remove_image' => ['nullable', 'boolean'],
        ];
    }
}
