<?php

namespace App\Logging;

class SensitiveLogRedactor
{
    public function __invoke(mixed $record): mixed
    {
        if (is_object($record) && method_exists($record, 'with')) {
            return $record->with(
                message: $this->redact((string) $record->message),
                context: $this->redactValue($record->context),
                extra: $this->redactValue($record->extra),
            );
        }
        if (is_array($record)) {
            if (isset($record['message'])) $record['message'] = $this->redact((string) $record['message']);
            foreach (['context', 'extra'] as $key) if (isset($record[$key])) $record[$key] = $this->redactValue($record[$key]);
        }
        return $record;
    }

    private function redact(string $value): string
    {
        $value = preg_replace('/([?&]token=)[^&\s<>"\']+/i', '$1[redacted]', $value) ?? $value;
        return preg_replace('/\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b/i', '[email-redacted]', $value) ?? $value;
    }

    private function redactValue(mixed $value): mixed
    {
        if (is_string($value)) return $this->redact($value);
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (strtolower((string) $key) === 'token') $value[$key] = '[redacted]';
                else $value[$key] = $this->redactValue($item);
            }
        }
        return $value;
    }
}
