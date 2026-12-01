<?php

namespace App\Http\Controllers;

use App\Actions\CreateProductAction;
use App\Http\Requests\StoreProductRequest;
use App\Services\CurrentClub;
use App\Services\ProductImages;
use Illuminate\Http\RedirectResponse;
use Throwable;

class ProductController extends Controller
{
    public function __invoke(StoreProductRequest $request, CreateProductAction $createProduct, ProductImages $images, CurrentClub $club): RedirectResponse
    {
        $data = $request->safe()->except('image');
        $data['image_path'] = $request->hasFile('image') ? $images->store($request->file('image'), $club->id()) : null;

        try {
            $createProduct->handle($data, $request->user()->getKey());
        } catch (Throwable $exception) {
            $images->delete($data['image_path']);

            throw $exception;
        }

        return back()->with('status', __('Товар создан.'));
    }
}
