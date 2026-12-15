<?php

namespace App\Services;

use Monolog\Formatter\LineFormatter;
use Monolog\LogRecord;

final class DiagnosticLogFormatter extends LineFormatter
{
    public function __construct()
    {
        parent::__construct(null, 'Y-m-d H:i:s', true, true, true);
    }

    protected function normalizeRecord(LogRecord $record): array
    {
        $data = parent::normalizeRecord($record);
        // At this point Monolog has converted exceptions and traces to strings.
        $data['message'] = DiagnosticPrivacy::message($data['message']);
        $data['context'] = $this->redact($data['context']);
        $data['extra'] = $this->redact($data['extra']);

        return $data;
    }

    private function redact(array $fields, int $depth = 0): array
    {
        if ($depth > $this->maxNormalizeDepth) {
            return ['[redacted]'];
        }

        foreach ($fields as $key => $value) {
            if (preg_match('/^(?:q|query|search|email|password|password_confirmation|authorization|cookie|secret|api[_-]?key|signature|url|body|chat_id|.*token)$/i', (string) $key)) {
                $fields[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $fields[$key] = $this->redact($value, $depth + 1);
            } elseif (is_string($value)) {
                $fields[$key] = DiagnosticPrivacy::message($value);
            }
        }

        return $fields;
    }
}
