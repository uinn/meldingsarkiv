<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Log\Logger;

final class RecordingLogger implements Logger
{
    /** @var list<string> */
    public array $warnings = [];
    /** @var list<string> */
    public array $infos = [];
    /** @var list<string> */
    public array $errors = [];

    public function info(string $message): void
    {
        $this->infos[] = $message;
    }

    public function warning(string $message): void
    {
        $this->warnings[] = $message;
    }

    public function error(string $message): void
    {
        $this->errors[] = $message;
    }
}
