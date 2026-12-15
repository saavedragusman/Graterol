<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

/**
 * Genera el par de claves VAPID para notificaciones Web Push nativas.
 */
class GenerateWebPushVapidKeysCommand extends Command
{
    protected $signature = 'webpush:vapid
        {--write : Escribe las claves en .env si aún no están configuradas}
        {--force : Sobrescribe claves existentes al usar --write}';

    protected $description = 'Genera claves pública y privada VAPID para Web Push';

    public function handle(): int
    {
        $keys = VAPID::createVapidKeys();
        $publicKey = $keys['publicKey'];
        $privateKey = $keys['privateKey'];

        if ((bool) $this->option('write')) {
            $written = $this->writeToEnv($publicKey, $privateKey, (bool) $this->option('force'));

            if (! $written) {
                $this->warn('Ya existen claves VAPID en .env. Use --force para sobrescribirlas.');

                return self::SUCCESS;
            }

            $this->info('Claves VAPID escritas en .env.');

            return self::SUCCESS;
        }

        $this->line("WEBPUSH_VAPID_PUBLIC_KEY={$publicKey}");
        $this->line("WEBPUSH_VAPID_PRIVATE_KEY={$privateKey}");

        return self::SUCCESS;
    }

    private function writeToEnv(string $publicKey, string $privateKey, bool $force): bool
    {
        $envPath = base_path('.env');

        if (! is_file($envPath)) {
            $this->error('No se encontró el archivo .env.');

            return false;
        }

        $contents = (string) file_get_contents($envPath);

        if (! $force && $this->hasConfiguredKeys($contents)) {
            return false;
        }

        $contents = $this->setEnvValue($contents, 'WEBPUSH_VAPID_PUBLIC_KEY', $publicKey);
        $contents = $this->setEnvValue($contents, 'WEBPUSH_VAPID_PRIVATE_KEY', $privateKey);

        file_put_contents($envPath, $contents);

        return true;
    }

    private function hasConfiguredKeys(string $contents): bool
    {
        preg_match('/^WEBPUSH_VAPID_PUBLIC_KEY=(.*)$/m', $contents, $pubMatch);
        preg_match('/^WEBPUSH_VAPID_PRIVATE_KEY=(.*)$/m', $contents, $privMatch);

        return isset($pubMatch[1], $privMatch[1])
            && trim($pubMatch[1]) !== ''
            && trim($privMatch[1]) !== '';
    }

    private function setEnvValue(string $contents, string $key, string $value): string
    {
        $pattern = "/^{$key}=.*$/m";
        $replacement = "{$key}={$value}";

        if (preg_match($pattern, $contents) === 1) {
            return (string) preg_replace($pattern, $replacement, $contents);
        }

        return rtrim($contents).PHP_EOL.$replacement.PHP_EOL;
    }
}
