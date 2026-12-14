<?php

namespace Tests\Unit;

use App\Logging\SensitiveLogRedactor;
use PHPUnit\Framework\TestCase;

class SensitiveLogRedactorTest extends TestCase
{
    public function test_tokens_and_email_addresses_are_redacted_from_log_record(): void
    {
        $record = (new SensitiveLogRedactor())([
            'message' => 'Link https://frontend.test/confirmar-cambio-email?token=secreto usuario@example.test',
            'context' => ['email' => 'persona@example.test', 'nested' => ['token' => 'otro-secreto']],
            'extra' => [],
        ]);
        $this->assertStringNotContainsString('secreto', $record['message']);
        $this->assertStringNotContainsString('usuario@example.test', $record['message']);
        $this->assertSame('[redacted]', $record['context']['nested']['token']);
        $this->assertStringNotContainsString('persona@example.test', $record['context']['email']);
    }
}
