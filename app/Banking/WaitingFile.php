<?php

namespace App\Banking;

/** A statement file between the steps of its import (WaitingFiles). */
final readonly class WaitingFile
{
    /**
     * @param  string  $id  what the pages name it by; '' for a file that is read and not kept
     * @param  int  $accountId  the bank or card account it was given for
     * @param  string  $name  the file's own name, tidied; never used as a path
     */
    public function __construct(
        public string $id,
        public int $accountId,
        public string $name,
        public string $bytes,
    ) {}
}
