<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Product photos on the public disk: the PC agent, the cash register and the staff app load them
 * by URL (ProductResource::imageUrl). Each upload gets a new random name, so caches never show an old photo.
 */
class ProductImages
{
    /** PNG and JPEG only: the Windows agent decodes them without extra codecs. */
    public const RULES = ['nullable', 'file', 'mimes:png,jpg,jpeg', 'max:2048', 'dimensions:min_width=32,min_height=32,max_width=4096,max_height=4096'];

    public function store(UploadedFile $file, int $clubId): string
    {
        $extension = $file->guessExtension() === 'png' ? 'png' : 'jpg';

        return $file->storeAs('products/'.$clubId, Str::random(40).'.'.$extension, 'public');
    }

    public function delete(?string $path): void
    {
        if (is_string($path) && $path !== '' && ! str_contains($path, '..')) {
            Storage::disk('public')->delete($path);
        }
    }
}
