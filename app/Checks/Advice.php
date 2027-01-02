<?php

namespace App\Checks;

/**
 * What Settings › About says under the faults of the check of stored documents
 * and files: where a good copy of a file is, whether figures are touched, and
 * what not to do. Only what is so of every fault it stands under.
 */
final class Advice
{
    /** Whose figures: said when one file is the only fault. */
    private const FIGURES = [
        'invoice' => 'The invoice\'s figures in the books are not affected.',
        'credit_note' => 'The credit note\'s figures in the books are not affected.',
        'estimate' => 'The estimate\'s figures are not affected.',
    ];

    /**
     * @param  array{found: int, faults: list<array{code: string, type: string, unreadable: bool, ...}>, unfinished: list<string>, folders: list<string>, ...}  $last  StoredCheckRecord::last()
     * @return list<string>
     */
    public static function on(array $last): array
    {
        $unread = array_filter($last['faults'], static fn (array $fault): bool => $fault['unreadable']);
        $files = array_filter(array_diff_key($last['faults'], $unread), static fn (array $fault): bool => in_array($fault['code'], FaultWords::OF_FILES, true));
        $records = array_diff_key($last['faults'], $unread, $files);
        $said = [];

        foreach ($last['folders'] as $folder) {
            $said[] = ucfirst($folder).' is missing or can\'t be opened, so every file in it counts as missing.';
        }

        if ($files !== []) {
            $one = count($files) === 1 && $last['found'] === 1;
            $missing = array_filter($files, static fn (array $fault): bool => str_ends_with($fault['code'], '_missing'));
            $before = match (count($missing)) {
                0 => 'the change',
                count($files) => $one ? 'it went missing' : 'they went missing',
                default => 'that',
            };
            $said[] = "Keep your backups: one made before {$before} holds ".($one ? 'the file as it was' : 'the files as they were').'. Restoring a whole backup also takes the books back to that day.'
                .($records === [] && $last['unfinished'] === [] ? ' '.($one ? self::FIGURES[$files[0]['type']] ?? 'The figures in the books are not affected.' : 'These are faults of files: the figures in the books are not affected.') : '');
        }

        if ($unread !== []) {
            $said[] = 'A file that could not be read may be open in another program, or '.config('anvil.name').' may not be allowed to read it. Whether it changed is not known. Check again later.';
        }

        if ($records !== []) {
            $said[] = 'Where records do not agree, something may have changed them outside '.config('anvil.name').', such as a database tool, and figures that come from them may be wrong. Keep your backups, do not void or enter anything again to make the check pass, and ask whoever looks after your books.';
        }

        if ($last['unfinished'] !== []) {
            $said[] = 'Not checked to the end: '.implode('; ', $last['unfinished']).'. So this is not a full result. Check again. If it happens again, the app\'s log says why.';
        }

        return $said;
    }
}
