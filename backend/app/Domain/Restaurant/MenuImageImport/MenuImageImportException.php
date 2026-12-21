<?php

namespace App\Domain\Restaurant\MenuImageImport;

/** A refusal with a stable API error code and HTTP status (switched off, daily limit, bad upload). */
class MenuImageImportException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status)
    {
        parent::__construct($message);
    }
}
