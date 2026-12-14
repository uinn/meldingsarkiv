<?php

namespace App\Api;

class ApiException extends \RuntimeException
{
    public function __construct(
        public readonly int $statusCode,
        public readonly string $responseBody,
        string $context = '',
    ) {
        $truncated = mb_substr($responseBody, 0, 200);
        $message = "HTTP {$statusCode}" . ($context !== '' ? " ({$context})" : '') . ": {$truncated}";
        parent::__construct($message, 0);
    }
}
