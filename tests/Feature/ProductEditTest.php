<?php

use App\Http\Resources\ProductResource;
use App\Models\ActivityLog;
use App\Models\Club;
use App\Models\ClubMembership;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(fn () => Storage::fake('public'));

/** A real PNG (GD is not on every machine, so UploadedFile::fake()->image() is not used). */
function productPng(string $name = 'photo.png', int $size = 64): UploadedFile
{
    $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    $rows = str_repeat("\0".str_repeat("\xff\x00\x69", $size), $size);
    $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $size, $size, 8, 2, 0, 0, 0)).$chunk('IDAT', gzcompress($rows)).$chunk('IEND', '');

    return UploadedFile::fake()->createWithContent($name, $png);
}

function warehouseProduct(array $attributes = []): Product
{
    $category = ProductCategory::query()->firstOrCreate(['name' => 'Напитки']);

    return Product::factory()->create(['sku' => 'COLA-05', 'name' => 'Coca Cola', 'category' => 'Напитки', 'product_category_id' => $category->id, 'price' => 700, 'quantity' => 5, ...$attributes]);
}

test('a product is created with a photo', function () {
    $owner = User::factory()->create();
    $category = ProductCategory::query()->create(['name' => 'Напитки']);

    $this->actingAs($owner)->post(route('warehouse.products.store'), [
        'sku' => 'COLA-05', 'name' => 'Coca Cola', 'product_category_id' => $category->id, 'price' => 700, 'quantity' => 3,
        'image' => productPng('cola.png'),
    ])->assertRedirect()->assertSessionHas('status');

    $product = Product::query()->sole();
    expect($product->image_path)->toStartWith('products/'.$product->club_id.'/')->toEndWith('.png');
    Storage::disk('public')->assertExists($product->image_path);
    expect(ProductResource::imageUrl($product, request()))->toEndWith('/storage/'.$product->image_path);
});

test('the warehouse edits product details and replaces the photo; stock stays', function () {
    $owner = User::factory()->create();
    $cola = warehouseProduct();
    Storage::disk('public')->put('products/old.jpg', 'jpg');
    $cola->forceFill(['image_path' => 'products/old.jpg'])->save();
    $snacks = ProductCategory::query()->create(['name' => 'Снеки']);

    $this->actingAs($owner)->get(route('warehouse'))->assertOk()
        ->assertSee('data-edit-product="'.$cola->id.'"', false)
        ->assertSee(ProductResource::imageUrl($cola, request()), false);

    $this->patch(route('warehouse.products.update', $cola), [
        'sku' => 'COLA-1L', 'name' => 'Coca Cola 1 л', 'product_category_id' => $snacks->id, 'price' => 950, 'quantity' => 99,
        'image' => productPng('new.png'),
    ])->assertRedirect(route('warehouse'))->assertSessionHas('status', 'Товар «Coca Cola 1 л» сохранён.');

    $cola->refresh();
    expect($cola)->sku->toBe('COLA-1L')->name->toBe('Coca Cola 1 л')->category->toBe('Снеки')
        ->product_category_id->toBe($snacks->id)->price->toBe('950.00')->quantity->toBe(5)
        ->image_path->toStartWith('products/'.$cola->club_id.'/');
    Storage::disk('public')->assertExists($cola->image_path);
    Storage::disk('public')->assertMissing('products/old.jpg');
    expect(ActivityLog::query()->where('event', 'product.updated')->sole()->details)->toHaveKeys(['sku', 'name', 'price', 'image_path']);
});

test('the photo can be removed, and an edit without a file keeps it', function () {
    $owner = User::factory()->create();
    $cola = warehouseProduct();
    Storage::disk('public')->put('products/cola.jpg', 'jpg');
    $cola->forceFill(['image_path' => 'products/cola.jpg'])->save();
    $fields = ['sku' => 'COLA-05', 'name' => 'Coca Cola', 'product_category_id' => $cola->product_category_id, 'price' => 800];

    $this->actingAs($owner)->patch(route('warehouse.products.update', $cola), $fields)->assertRedirect();
    expect($cola->fresh()->image_path)->toBe('products/cola.jpg');
    Storage::disk('public')->assertExists('products/cola.jpg');

    $this->patch(route('warehouse.products.update', $cola), [...$fields, 'remove_image' => '1'])->assertRedirect();
    expect($cola->fresh()->image_path)->toBeNull();
    Storage::disk('public')->assertMissing('products/cola.jpg');
});

test('a wrong file or a taken SKU is refused and nothing is stored', function () {
    $owner = User::factory()->create();
    $cola = warehouseProduct();
    warehouseProduct(['sku' => 'FANTA', 'name' => 'Fanta']);
    $fields = ['sku' => 'COLA-05', 'name' => 'Coca Cola', 'product_category_id' => $cola->product_category_id, 'price' => 700];

    $this->actingAs($owner)->patch(route('warehouse.products.update', $cola), [...$fields, 'image' => UploadedFile::fake()->create('cola.svg', 10, 'image/svg+xml')])
        ->assertSessionHasErrors('image');
    $this->patch(route('warehouse.products.update', $cola), [...$fields, 'sku' => 'FANTA', 'image' => productPng('cola.png')])
        ->assertSessionHasErrors('sku');

    expect($cola->fresh()->image_path)->toBeNull()
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

test('editing needs the warehouse.update right and only reaches products of the current club', function () {
    User::factory()->create(); // the owner
    $manager = User::factory()->create();
    $membership = ClubMembership::query()->where('user_id', $manager->id)->sole();
    $membership->forceFill(['role' => 'manager', 'permissions' => ['warehouse.update' => false]])->save();
    $cola = warehouseProduct();
    $fields = ['sku' => 'X', 'name' => 'X', 'product_category_id' => $cola->product_category_id, 'price' => 1];

    $this->actingAs($manager)->get(route('warehouse'))->assertOk()->assertDontSee('id="edit-modal"', false)->assertDontSee(__('Изменить товар'));
    $this->patch(route('warehouse.products.update', $cola), $fields)->assertForbidden();
    expect($cola->fresh()->name)->toBe('Coca Cola');

    $other = Club::query()->create(['name' => 'Other', 'slug' => 'other']);
    $foreign = Product::withoutGlobalScope('club')->forceCreate(['club_id' => $other->id, 'sku' => 'F', 'name' => 'Чужой', 'category' => 'x', 'price' => 1, 'quantity' => 1]);
    $membership->forceFill(['permissions' => null])->save();
    $this->patch(route('warehouse.products.update', $foreign), $fields)->assertNotFound();
    expect(Product::withoutGlobalScope('club')->find($foreign->id)->name)->toBe('Чужой');
});
