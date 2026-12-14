<?php

namespace App\Jobs;

use App\Events\MessagePreviewUpdated;
use App\Models\Message;
use App\Support\LinkPreviewFetcher;
use App\Support\LinkPreviewPresenter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Obtiene una sola vez la vista previa de un mensaje y emite message.preview.
 * Un fallo de red, parseo o almacenamiento deja link_preview null y no impide
 * que el mensaje ya creado siga existiendo.
 */
class FetchLinkPreview implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Un único intento: sin reintentos infinitos. */
    public int $tries = 1;

    public function __construct(
        public int $messageId,
        public string $url,
    ) {}

    public function handle(LinkPreviewFetcher $fetcher): void
    {
        try {
            $message = Message::find($this->messageId);
        } catch (\Throwable) {
            return;
        }
        if (!$message) {
            return;
        }

        $result = null;
        try {
            $result = $fetcher->fetch($this->url);
        } catch (\Throwable) {
            $result = null;
        }

        try {
            $message->forceFill([
                'link_preview' => $result === null ? null : [
                    'url' => $result['url'],
                    'title' => $result['title'],
                    'description' => $result['description'],
                    'site_name' => $result['site_name'],
                ],
                'link_preview_image' => $result === null ? null : ($result['image_key'] ?? null),
            ])->save();
            $message->refresh();

            event(new MessagePreviewUpdated(
                (int) $message->conversation_id,
                (int) $message->id,
                LinkPreviewPresenter::forMessage($message)
            ));
        } catch (\Throwable $exception) {
            // Sin datos personales ni URL del enlace en el log.
            Log::warning('No se pudo actualizar o emitir la vista previa del mensaje.', [
                'message_id' => $this->messageId,
                'exception' => $exception::class,
            ]);
        }
    }
}
