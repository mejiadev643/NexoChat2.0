<?php

namespace App\Support;

use App\Models\Message;

/**
 * Serialización pública de la vista previa de un mensaje.
 *
 * Nunca expone la clave de almacenamiento `link_preview_image`: si existe
 * imagen devuelve la URL del endpoint autenticado que la sirve.
 */
final class LinkPreviewPresenter
{
    /**
     * @return array{url: string, title: ?string, description: ?string, site_name: ?string, image_url: ?string}|null
     */
    public static function forMessage(Message $message): ?array
    {
        $preview = $message->link_preview;
        if (is_string($preview)) {
            $decoded = json_decode($preview, true);
            $preview = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($preview)) {
            return null;
        }

        $url = $preview['url'] ?? null;
        if (!is_string($url) || $url === '') {
            return null;
        }

        $imageKey = $message->link_preview_image;
        $hasImage = is_string($imageKey) && $imageKey !== '';

        return [
            'url' => $url,
            'title' => self::nullableString($preview['title'] ?? null),
            'description' => self::nullableString($preview['description'] ?? null),
            'site_name' => self::nullableString($preview['site_name'] ?? null),
            'image_url' => $hasImage
                ? route('messages.preview-image', ['messageId' => $message->id], false)
                : null,
        ];
    }

    private static function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
