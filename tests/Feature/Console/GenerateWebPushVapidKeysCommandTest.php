<?php

declare(strict_types=1);

it('generates VAPID public and private keys via webpush:vapid', function () {
    $this->artisan('webpush:vapid')
        ->expectsOutputToContain('WEBPUSH_VAPID_PUBLIC_KEY=')
        ->expectsOutputToContain('WEBPUSH_VAPID_PRIVATE_KEY=')
        ->assertSuccessful();
});
