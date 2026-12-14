<?php

namespace App\Support;

/**
 * Detección de MIME por contenido.
 *
 * `finfo` identifica cualquier contenedor WebM como `video/webm`, también las
 * notas de voz de MediaRecorder, que sólo llevan pista de audio. Para no
 * clasificar audio como vídeo se inspecciona el bloque EBML `Tracks` y se
 * distingue si existe alguna pista de vídeo (TrackType 1) o sólo de audio
 * (TrackType 2). El MIME resultante sigue siendo `audio/webm` o `video/webm`.
 */
final class MediaMimeDetector
{
    public static function detect(string $path): string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (!is_string($mime) || $mime === '') {
            return 'application/octet-stream';
        }
        if ($mime === 'video/webm' && self::isAudioOnlyWebm($path)) {
            return 'audio/webm';
        }

        return $mime;
    }

    private static function isAudioOnlyWebm(string $path): bool
    {
        // La cabecera Tracks de WebM aparece al inicio; no hace falta leer 25 MiB.
        $data = @file_get_contents($path, false, null, 0, 1048576);
        if ($data === false || strlen($data) < 4) {
            return false;
        }

        $trackTypes = [];
        self::scan($data, 0, strlen($data), $trackTypes);

        return in_array(2, $trackTypes, true) && !in_array(1, $trackTypes, true);
    }

    /**
     * Recorre los contenedores EBML necesarios para localizar TrackType.
     *
     * @param  array<int, int>  $trackTypes
     */
    private static function scan(string $data, int $start, int $end, array &$trackTypes): void
    {
        $pos = $start;
        while ($pos < $end) {
            $id = self::readId($data, $pos, $end);
            if ($id === null) {
                return;
            }
            [$elementId, $pos] = $id;

            $size = self::readSize($data, $pos, $end);
            if ($size === null) {
                return;
            }
            [$length, $pos, $unknown] = $size;

            $contentEnd = $unknown ? $end : min($end, $pos + $length);

            if (in_array($elementId, [0x18538067, 0x1654AE6B, 0xAE], true)) {
                self::scan($data, $pos, $contentEnd, $trackTypes);
            } elseif ($elementId === 0x83) {
                $value = 0;
                for ($i = $pos; $i < $contentEnd; $i++) {
                    $value = ($value << 8) | ord($data[$i]);
                }
                $trackTypes[] = $value;
            }

            if ($unknown || $contentEnd <= $pos) {
                return;
            }
            $pos = $contentEnd;
        }
    }

    /** @return array{0: int, 1: int}|null */
    private static function readId(string $data, int $pos, int $end): ?array
    {
        if ($pos >= $end) {
            return null;
        }
        $first = ord($data[$pos]);
        if ($first === 0) {
            return null;
        }

        $length = 1;
        $mask = 0x80;
        while ($length <= 4 && ($first & $mask) === 0) {
            $length++;
            $mask >>= 1;
        }
        if ($length > 4 || $pos + $length > $end) {
            return null;
        }

        $id = 0;
        for ($i = $pos; $i < $pos + $length; $i++) {
            $id = ($id << 8) | ord($data[$i]);
        }

        return [$id, $pos + $length];
    }

    /** @return array{0: int, 1: int, 2: bool}|null */
    private static function readSize(string $data, int $pos, int $end): ?array
    {
        if ($pos >= $end) {
            return null;
        }
        $first = ord($data[$pos]);
        if ($first === 0) {
            return null;
        }

        $length = 1;
        $mask = 0x80;
        while ($length <= 8 && ($first & $mask) === 0) {
            $length++;
            $mask >>= 1;
        }
        if ($length > 8 || $pos + $length > $end) {
            return null;
        }

        $value = $first & ($mask - 1);
        $allOnes = ($first & ($mask - 1)) === ($mask - 1);
        for ($i = 1; $i < $length; $i++) {
            $byte = ord($data[$pos + $i]);
            $value = ($value << 8) | $byte;
            $allOnes = $allOnes && $byte === 0xFF;
        }

        return [$value, $pos + $length, $allOnes];
    }
}
