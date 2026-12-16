<?php

declare(strict_types=1);

use App\Domain\Catalog\Actions\OptimizeProductImageAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

it('optimizes landscape JPG and portrait PNG images to 600x600 WebP', function (string $filename, int $width, int $height) {
    Storage::fake('public');

    $file = UploadedFile::fake()->image($filename, $width, $height);
    $path = (new OptimizeProductImageAction)->execute($file);

    expect($path)->toStartWith('products/')
        ->and($path)->toEndWith('.webp');

    Storage::disk('public')->assertExists($path);

    $storedBinary = Storage::disk('public')->get($path);
    $info = getimagesizefromstring($storedBinary);

    expect($info)->toBeArray()
        ->and($info[0])->toBe(600)
        ->and($info[1])->toBe(600)
        ->and($info[2])->toBe(IMAGETYPE_WEBP)
        ->and($info['mime'])->toBe('image/webp');
})->with([
    'landscape jpg' => ['pollo.jpg', 1200, 900],
    'portrait png' => ['lomito.png', 800, 1400],
    'smaller image' => ['chica.jpg', 300, 200],
]);

it('rejects an invalid non-image file without writing to storage', function () {
    Storage::fake('public');

    $corrupt = UploadedFile::fake()->createWithContent('fake.jpg', 'not-an-image-binary');

    expect(fn () => (new OptimizeProductImageAction)->execute($corrupt))
        ->toThrow(InvalidArgumentException::class);

    expect(Storage::disk('public')->allFiles('products'))->toBeEmpty();
});
