<?php

namespace Tests\Unit;

use App\Casts\EncryptedContent;
use App\Models\Message;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

class EncryptedContentCastTest extends TestCase
{
    public function test_cast_encrypts_plaintext_and_decrypts_it_back(): void
    {
        $cast = new EncryptedContent();
        $model = new Message();
        $encrypted = $cast->set($model, 'content', 'Texto de prueba', []);

        $this->assertIsString($encrypted);
        $this->assertNotSame('Texto de prueba', $encrypted);
        $this->assertSame('Texto de prueba', Crypt::decryptString($encrypted));
        $this->assertSame('Texto de prueba', $cast->get($model, 'content', $encrypted, []));
    }

    public function test_cast_keeps_null_empty_and_already_encrypted_values(): void
    {
        $cast = new EncryptedContent();
        $model = new Message();

        $this->assertNull($cast->set($model, 'content', null, []));
        $this->assertSame('', $cast->set($model, 'content', '', []));

        $encrypted = Crypt::encryptString('Ya cifrado');
        $this->assertSame($encrypted, $cast->set($model, 'content', $encrypted, []));
    }

    public function test_cast_returns_legacy_plaintext_when_decryption_fails(): void
    {
        $cast = new EncryptedContent();

        $this->assertSame('Texto legado', $cast->get(new Message(), 'content', 'Texto legado', []));
    }
}
