<?php

namespace App\Services\Till;

/**
 * A run of raw bytes a Java class wrote for itself inside an object stream
 * (its primitives), as SharedTicketDecoder reads them.
 */
final class JavaBlock
{
    public function __construct(public readonly string $bytes) {}
}
