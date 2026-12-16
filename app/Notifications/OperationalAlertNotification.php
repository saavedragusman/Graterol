<?php

declare(strict_types=1);

namespace App\Notifications;

use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Notifications\Notification;

/**
 * Notificación operativa persistida en base de datos compatible con Filament 5
 * (`format: filament` + acción clicable) y la API JSON del buzón de la PWA.
 *
 * Se despacha de forma síncrona tras el commit (DEC-NOTIF-04), sin requerir worker de cola.
 */
class OperationalAlertNotification extends Notification
{
    /**
     * @param  'info'|'warning'|'danger'|'success'  $tone
     * @param  'pending_receipt'|'butchery_deviation'|'sync_discrepancy'|'batch_expiry'  $category
     */
    public function __construct(
        public readonly string $title,
        public readonly string $body,
        public readonly string $url,
        public readonly string $tone,
        public readonly string $category,
        public readonly ?string $dedupeKey = null,
        public readonly string $actionLabel = 'Ver detalle',
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $filament = FilamentNotification::make()
            ->title($this->title)
            ->body($this->body)
            ->icon($this->resolveIcon())
            ->status($this->tone)
            ->actions([
                Action::make('view')
                    ->label($this->actionLabel)
                    ->url($this->url)
                    ->markAsRead(),
            ]);

        return array_merge($filament->getDatabaseMessage(), [
            'url' => $this->url,
            'tone' => $this->tone,
            'category' => $this->category,
            'dedupe_key' => $this->dedupeKey,
        ]);
    }

    private function resolveIcon(): string
    {
        return match ($this->category) {
            'pending_receipt' => 'heroicon-o-inbox-arrow-down',
            'butchery_deviation' => 'heroicon-o-exclamation-triangle',
            'sync_discrepancy' => 'heroicon-o-arrow-path-rounded-square',
            'batch_expiry' => 'heroicon-o-clock',
        };
    }
}
