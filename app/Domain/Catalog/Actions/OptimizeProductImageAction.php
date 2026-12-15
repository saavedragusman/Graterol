<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\Models\Product;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Optimiza las imágenes de productos recortando al centro (cover 1:1),
 * escalando a 600×600 px y convirtiendo a formato WebP antes de guardarlas.
 */
class OptimizeProductImageAction
{
    public const TARGET_SIZE = 600;

    public const WEBP_QUALITY = 80;

    public function execute(
        UploadedFile $file,
        string $disk = 'public',
        string $directory = Product::IMAGE_DIRECTORY,
    ): string {
        if (! function_exists('imagewebp')) {
            throw new RuntimeException('La extensión GD con soporte WebP no está disponible.');
        }

        $binary = $file->get();

        if (! is_string($binary) || $binary === '') {
            throw new InvalidArgumentException('No se pudo leer la imagen subida.');
        }

        $source = @imagecreatefromstring($binary);

        if ($source === false) {
            throw new InvalidArgumentException('El archivo subido no es una imagen válida.');
        }

        $source = $this->orientFromExif($source, $file);

        // PNG/GIF indexados deben pasar a color verdadero para conservar transparencia en WebP.
        if (! imageistruecolor($source)) {
            imagepalettetotruecolor($source);
        }

        $srcWidth = imagesx($source);
        $srcHeight = imagesy($source);
        $side = min($srcWidth, $srcHeight);
        $srcX = intdiv($srcWidth - $side, 2);
        $srcY = intdiv($srcHeight - $side, 2);

        $canvas = imagecreatetruecolor(self::TARGET_SIZE, self::TARGET_SIZE);

        if ($canvas === false) {
            throw new RuntimeException('No se pudo crear el lienzo para optimizar la imagen.');
        }

        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);

        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);

        if ($transparent === false) {
            throw new RuntimeException('No se pudo asignar el canal alfa de la imagen.');
        }

        imagefilledrectangle($canvas, 0, 0, self::TARGET_SIZE, self::TARGET_SIZE, $transparent);

        imagecopyresampled(
            $canvas,
            $source,
            0,
            0,
            $srcX,
            $srcY,
            self::TARGET_SIZE,
            self::TARGET_SIZE,
            $side,
            $side,
        );

        ob_start();
        $encoded = imagewebp($canvas, null, self::WEBP_QUALITY);
        $webpBinary = ob_get_clean();

        if (! $encoded || ! is_string($webpBinary) || $webpBinary === '') {
            throw new RuntimeException('No se pudo convertir la imagen a WebP.');
        }

        $cleanDirectory = trim($directory, '/');
        $path = ($cleanDirectory !== '' ? $cleanDirectory.'/' : '').strtolower((string) Str::ulid()).'.webp';

        $stored = Storage::disk($disk)->put($path, $webpBinary, ['visibility' => 'public']);

        if (! $stored) {
            throw new RuntimeException('No se pudo guardar la imagen optimizada.');
        }

        return $path;
    }

    private function orientFromExif(GdImage $image, UploadedFile $file): GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }

        $realPath = $file->getRealPath();

        if (! is_string($realPath) || ! is_file($realPath)) {
            return $image;
        }

        $exif = @exif_read_data($realPath);

        if (! is_array($exif) || ! isset($exif['Orientation'])) {
            return $image;
        }

        $angle = match ((int) $exif['Orientation']) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => null,
        };

        if ($angle === null) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);

        return $rotated !== false ? $rotated : $image;
    }
}
