<?php

declare(strict_types=1);

use App\Domain\Settings\CompanySettings;
use App\Domain\Settings\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('serves a valid dynamic web manifest and fallback PNG icons when no company logo is configured [C6][BR-26]', function () {
    $response = $this->get('/manifest.webmanifest');

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/manifest+json; charset=utf-8')
        ->assertJsonPath('name', 'ERP — POS')
        ->assertJsonPath('short_name', 'POS')
        ->assertJsonPath('start_url', '/pos')
        ->assertJsonPath('theme_color', '#A51016');

    foreach (['192' => 192, '512' => 512, '512-maskable' => 512] as $variant => $expectedSize) {
        $icon = $this->get("/pwa-icon/{$variant}.png");
        $icon->assertOk()->assertHeader('Content-Type', 'image/png');

        $bytes = $icon->getFile()->getContent();
        $info = getimagesizefromstring($bytes);
        expect($info)->not->toBeFalse()
            ->and($info[0])->toBe($expectedSize)
            ->and($info[1])->toBe($expectedSize);
    }

    $this->get('/pwa-icon/999.png')->assertNotFound();
});

it('uses configured company name, brand color, and square-rendered logo for the PWA installer [C6][BR-26]', function () {
    Storage::fake('public');

    $logo = imagecreatetruecolor(240, 120);
    $red = imagecolorallocate($logo, 180, 20, 30);
    imagefilledrectangle($logo, 0, 0, 240, 120, $red);
    ob_start();
    imagepng($logo);
    $logoBytes = (string) ob_get_clean();
    imagedestroy($logo);

    Storage::disk('public')->put('branding/demo-logo.png', $logoBytes);

    Setting::query()->updateOrCreate(['key' => CompanySettings::NAME], ['value' => 'Carnes Demo']);
    Setting::query()->updateOrCreate(['key' => CompanySettings::BRAND_COLOR], ['value' => '#123456']);
    Setting::query()->updateOrCreate(['key' => CompanySettings::LOGO_PATH], ['value' => 'branding/demo-logo.png']);

    $manifest = $this->get('/manifest.webmanifest');
    $manifest->assertOk()
        ->assertJsonPath('name', 'Carnes Demo — POS')
        ->assertJsonPath('short_name', 'Carnes Demo')
        ->assertJsonPath('theme_color', '#123456');

    $icon192 = $this->get('/pwa-icon/192.png');
    $icon192->assertOk()->assertHeader('Content-Type', 'image/png');
    $info = getimagesizefromstring((string) $icon192->getContent());
    expect($info)->not->toBeFalse()
        ->and($info[0])->toBe(192)
        ->and($info[1])->toBe(192);

    // El centro del ícono renderizado contiene el color del logo configurado (#B4141E), no el genérico.
    $rendered = imagecreatefromstring((string) $icon192->getContent());
    expect($rendered)->not->toBeFalse();
    $centerRgb = imagecolorat($rendered, 96, 96);
    $r = ($centerRgb >> 16) & 0xFF;
    $g = ($centerRgb >> 8) & 0xFF;
    $b = $centerRgb & 0xFF;
    imagedestroy($rendered);

    expect($r)->toBe(180)->and($g)->toBe(20)->and($b)->toBe(30);
});
