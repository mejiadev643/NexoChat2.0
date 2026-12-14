<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * Cifra el contenido de los mensajes con la clave de la aplicación (APP_KEY)
 * antes de guardarlo y lo descifra al leerlo.
 */
class EncryptedContent implements CastsAttributes
{
    /**
     * Descifra el valor almacenado. Si la fila es legada en claro o fue cifrada
     * con otra clave, devuelve el valor original sin lanzar excepción.
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value === null || ! is_string($value) || $value === '') {
            return $value;
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return $value;
        }
    }

    /**
     * Cifra el contenido antes de persistirlo. Mantiene null, cadena vacía y
     * payloads ya cifrables para evitar el doble cifrado.
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value === null || ! is_string($value) || $value === '') {
            return $value;
        }

        try {
            Crypt::decryptString($value);

            return $value;
        } catch (DecryptException) {
            return Crypt::encryptString($value);
        }
    }
}
