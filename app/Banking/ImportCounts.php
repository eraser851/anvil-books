<?php

namespace App\Banking;

/** What became of a file's lines: six counts that add up to them (R6). */
final readonly class ImportCounts
{
    public function __construct(
        public int $new = 0,
        public int $alreadyHere = 0,
        public int $looksAlike = 0,
        public int $beforeStart = 0,
        public int $reconciled = 0,
        public int $leftOut = 0,
    ) {}

    public function lines(): int
    {
        return $this->new + $this->alreadyHere + $this->looksAlike + $this->beforeStart + $this->reconciled + $this->leftOut;
    }

    /** @return array<string, int> as bank_imports keeps them */
    public function columns(): array
    {
        return [
            'file_lines' => $this->lines(),
            'new_count' => $this->new,
            'already_here_count' => $this->alreadyHere,
            'looks_alike_count' => $this->looksAlike,
            'before_start_count' => $this->beforeStart,
            'reconciled_count' => $this->reconciled,
            'left_out_count' => $this->leftOut,
        ];
    }
}
