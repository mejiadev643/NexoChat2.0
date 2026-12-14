<?php

namespace App\Console\Commands;

use App\Casts\EncryptedContent;
use App\Models\Message;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Cifra en lotes el contenido en claro de mensajes existentes.
 *
 * Es idempotente: omite las filas cuyo contenido ya se puede descifrar.
 */
class EncryptMessageContent extends Command
{
    protected $signature = 'messages:encrypt-content {--dry-run : Cuenta las filas en claro sin escribir en la base de datos}';

    protected $description = 'Cifra en lotes el contenido en claro de los mensajes existentes';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $cast = new EncryptedContent();
        $model = new Message();
        $pending = 0;
        $encrypted = 0;

        DB::table('messages')
            ->select('id', 'content')
            ->whereNotNull('content')
            ->chunkById(200, function ($rows) use ($cast, $model, $dryRun, &$pending, &$encrypted) {
                foreach ($rows as $row) {
                    $content = $row->content;
                    if (! is_string($content) || $content === '') {
                        continue;
                    }

                    // Si ya se puede descifrar, la fila ya está cifrada con la clave actual.
                    try {
                        Crypt::decryptString($content);
                        continue;
                    } catch (DecryptException) {
                        // Fila legada en claro (o ilegible): se cifra con el cast.
                    }

                    $pending++;
                    if ($dryRun) {
                        continue;
                    }

                    $value = $cast->set($model, 'content', $content, []);
                    DB::table('messages')->where('id', $row->id)->update(['content' => $value]);
                    $encrypted++;
                }
            });

        if ($dryRun) {
            $this->info("Mensajes en claro detectados: {$pending}");
        } else {
            $this->info("Mensajes cifrados: {$encrypted}");
        }

        return self::SUCCESS;
    }
}
