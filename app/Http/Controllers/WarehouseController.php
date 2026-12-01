<?php

namespace App\Http\Controllers;

use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\StockMovement;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WarehouseController extends Controller
{
    public function __invoke(Request $request): View
    {
        $products = Product::query()
            ->select(['id', 'name', 'quantity'])
            ->orderBy('name')
            ->get();
        $stock = Product::query()
            ->select(['id', 'sku', 'name', 'category', 'product_category_id', 'price', 'quantity', 'image_path'])
            ->orderBy('name')
            ->paginate(50);

        $movements = StockMovement::query()
            ->select(['id', 'product_id', 'type', 'quantity', 'balance_after', 'note', 'created_at'])
            ->with('product:id,name')
            ->latest()
            ->limit(10)
            ->get();

        return view('warehouse', [
            'products' => $products,
            'stock' => $stock,
            'images' => $stock->getCollection()->mapWithKeys(fn (Product $product): array => [$product->id => ProductResource::imageUrl($product, $request)]),
            'categories' => ProductCategory::query()->withCount('products')->orderBy('name')->get(),
            'movements' => $movements,
        ]);
    }
}
