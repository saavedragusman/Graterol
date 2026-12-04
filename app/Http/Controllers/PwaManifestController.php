<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Settings\CompanySettings;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Sirve el manifest PWA y los íconos del instalador con la marca configurada
 * en CompanySettings (C6, BR-26), con respaldo al ícono genérico del producto.
 */
class PwaManifestController extends Controller
{
    private const VARIANTS = [
        '192' => ['size' => 192, 'maskable' => false, 'fallback' => 'icons/pwa-icon-192.png'],
        '512' => ['size' => 512, 'maskable' => false, 'fallback' => 'icons/pwa-icon-512.png'],
        '512-maskable' => ['size' => 512, 'maskable' => true, 'fallback' => 'icons/pwa-icon-maskable-512.png'],
    ];

    public function manifest(CompanySettings $company): Response
    {
        $companyName = $company->name();
        $shortName = $companyName === CompanySettings::DEFAULT_NAME
            ? 'POS'
            : Str::limit($companyName, 24, '');
        $version = substr(sha1(($company->logoPath() ?? 'default').'|'.$company->brandColor()), 0, 10);

        $payload = [
            'id' => '/pos',
            'name' => "{$companyName} — POS",
            'short_name' => $shortName,
            'description' => 'Punto de venta PWA con soporte sin conexión.',
            'lang' => 'es-VE',
            'start_url' => '/pos',
            'scope' => '/',
            'display' => 'standalone',
            'orientation' => 'any',
            'background_color' => '#F7F3EE',
            'theme_color' => $company->brandColor(),
            'icons' => [
                [
                    'src' => "/pwa-icon/192.png?v={$version}",
                    'sizes' => '192x192',
                    'type' => 'image/png',
                    'purpose' => 'any',
                ],
                [
                    'src' => "/pwa-icon/512.png?v={$version}",
                    'sizes' => '512x512',
                    'type' => 'image/png',
                    'purpose' => 'any',
                ],
                [
                    'src' => "/pwa-icon/512-maskable.png?v={$version}",
                    'sizes' => '512x512',
                    'type' => 'image/png',
                    'purpose' => 'maskable',
                ],
            ],
        ];

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        return response($json !== false ? $json : '{}', 200, [
            'Content-Type' => 'application/manifest+json; charset=utf-8',
            'Cache-Control' => 'no-cache, must-revalidate',
        ]);
    }

    public function icon(string $variant, CompanySettings $company): Response|BinaryFileResponse
    {
        if (! isset(self::VARIANTS[$variant])) {
            abort(404);
        }

        $spec = self::VARIANTS[$variant];
        $pngBytes = $this->renderConfiguredLogo($company->logoPath(), $spec['size'], $spec['maskable']);

        if ($pngBytes !== null) {
            return response($pngBytes, 200, [
                'Content-Type' => 'image/png',
                'Cache-Control' => 'public, max-age=86400',
            ]);
        }

        return response()->file(public_path($spec['fallback']), [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    /**
     * Centra y escala el logo configurado sobre un lienzo cuadrado PNG listo para escritorio y móvil.
     *
     * @param  int<1, max>  $size
     */
    private function renderConfiguredLogo(?string $logoPath, int $size, bool $maskable): ?string
    {
        if ($logoPath === null || ! Storage::disk('public')->exists($logoPath)) {
            return null;
        }

        $raw = Storage::disk('public')->get($logoPath);

        if ($raw === null || $raw === '') {
            return null;
        }

        $source = @imagecreatefromstring($raw);

        if ($source === false) {
            return null;
        }

        $srcW = imagesx($source);
        $srcH = imagesy($source);
        $canvas = imagecreatetruecolor($size, $size);

        if ($canvas === false) {
            imagedestroy($source);

            return null;
        }

        imagealphablending($canvas, true);
        imagesavealpha($canvas, true);

        $white = imagecolorallocate($canvas, 255, 255, 255);

        if ($white !== false) {
            imagefilledrectangle($canvas, 0, 0, $size, $size, $white);
        }

        // Maskable deja zona segura del 18 % por lado; ícono estándar deja margen limpio del 8 %.
        $innerPercent = $maskable ? 64 : 84;
        $maxInner = max(1, intdiv($size * $innerPercent, 100));

        if ($srcW >= $srcH) {
            $dstW = $maxInner;
            $dstH = max(1, intdiv($srcH * $maxInner, $srcW));
        } else {
            $dstH = $maxInner;
            $dstW = max(1, intdiv($srcW * $maxInner, $srcH));
        }

        $dstX = intdiv($size - $dstW, 2);
        $dstY = intdiv($size - $dstH, 2);

        imagecopyresampled($canvas, $source, $dstX, $dstY, 0, 0, $dstW, $dstH, $srcW, $srcH);

        ob_start();
        imagepng($canvas, null, 9);
        $output = ob_get_clean();

        imagedestroy($canvas);
        imagedestroy($source);

        return is_string($output) && $output !== '' ? $output : null;
    }
}
