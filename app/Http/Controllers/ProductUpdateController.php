<?php

namespace App\Http\Controllers;

use App\Actions\UpdateProductAction;
use App\Http\Requests\UpdateProductRequest;
use App\Models\Product;
use App\Services\CurrentClub;
use App\Services\ProductImages;
use Illuminate\Http\RedirectResponse;
use Throwable;

/** Edits a product in the warehouse (the "warehouse.update" right): details and photo. */
class ProductUpdateController extends Controller
{
    public function __invoke(UpdateProductRequest $request, Product $product, UpdateProductAction $update, ProductImages $images, CurrentClub $club): RedirectResponse
    {
        $data = $request->safe()->only(['sku', 'name', 'product_category_id', 'price']);
        $previous = $product->image_path;
        $uploaded = $request->hasFile('image') ? $images->store($request->file('image'), $club->id()) : null;

        if ($uploaded !== null) {
            $data['image_path'] = $uploaded;
        } elseif ($request->boolean('remove_image')) {
            $data['image_path'] = null;
        }

        try {
            $update->handle($product, $data, $request->user()->getKey());
        } catch (Throwable $exception) {
            $images->delete($uploaded);

            throw $exception;
        }

        if (array_key_exists('image_path', $data) && $previous !== $data['image_path']) {
            $images->delete($previous);
        }

        return redirect()->route('warehouse', $request->only('page'))->with('status', __('Товар «:product» сохранён.', ['product' => $data['name']]));
    }
}
