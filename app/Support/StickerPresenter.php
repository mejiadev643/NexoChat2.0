<?php

namespace App\Support;

use App\Models\Sticker;

/**
 * Serialización pública de stickers.
 *
 * Nunca expone `storage_key`: las imágenes se sirven siempre por el endpoint
 * autenticado `/api/stickers/{id}/image`.
 */
final class StickerPresenter
{
    /**
     * Recurso completo usado por los endpoints de stickers.
     *
     * @return array{id: int, image_url: ?string, width: ?int, height: ?int, is_favorite: bool, collection_id: ?int}
     */
    public static function data(Sticker $sticker): array
    {
        return [
            'id' => (int) $sticker->id,
            'image_url' => self::imageUrl($sticker),
            'width' => self::dimension($sticker->width),
            'height' => self::dimension($sticker->height),
            'is_favorite' => (bool) $sticker->is_favorite,
            'collection_id' => $sticker->sticker_collection_id !== null
                ? (int) $sticker->sticker_collection_id
                : null,
        ];
    }

    /**
     * Sticker embebido en la serialización de un mensaje (REST y eventos).
     *
     * @return array{id: int, image_url: ?string, width: ?int, height: ?int}
     */
    public static function summary(Sticker $sticker): array
    {
        return [
            'id' => (int) $sticker->id,
            'image_url' => self::imageUrl($sticker),
            'width' => self::dimension($sticker->width),
            'height' => self::dimension($sticker->height),
        ];
    }

    /**
     * Stickers anteriores a las dimensiones guardadas quedan en null (se tratan como 4:4).
     */
    private static function dimension(mixed $value): ?int
    {
        return $value !== null ? (int) $value : null;
    }

    public static function imageUrl(Sticker $sticker): ?string
    {
        $key = $sticker->storage_key;
        if (!is_string($key) || $key === '') {
            return null;
        }

        return '/api/stickers/'.$sticker->id.'/image';
    }
}
