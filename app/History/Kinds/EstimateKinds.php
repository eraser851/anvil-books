<?php

namespace App\History\Kinds;

use App\History\Action;
use App\History\Group;
use App\History\Kind;
use App\History\Record;
use App\History\Row;
use App\History\Values;
use App\Models\EstimateAnswer;

/** Estimates, their drafts and answers. */
final class EstimateKinds
{
    /** @return array<string, Kind> */
    public static function all(): array
    {
        return [
            Action::ESTIMATE_DRAFT_CREATED => self::draft('started'),
            Action::ESTIMATE_DRAFT_CHANGED => self::draft('changed'),
            Action::ESTIMATE_DRAFT_DISCARDED => self::draft('discarded'),

            Action::ESTIMATE_ISSUED => new Kind(
                Group::Estimates,
                static fn (Record $r): string => "{$r->is->text('number')} issued to {$r->is->contact('contact_id')}, {$r->is->money('total_minor')}",
                static function (Record $r): array {
                    $r->is->leave('draft_id', 'pdf_sha256');

                    return [
                        new Row('Estimate', $r->is->text('number')),
                        new Row('For', $r->is->contact('contact_id')),
                        new Row('Date', $r->is->date('estimate_date')),
                        new Row('Good until', $r->is->date('good_until')),
                        new Row('In place of', self::replaces($r->is)),
                        new Row('Total', $r->is->money('total_minor')),
                        new Row('Sales tax in it', $r->is->money('tax_minor', zero: false)),
                    ];
                },
                self::estimate(...),
            ),

            Action::ESTIMATE_ANSWERED => new Kind(
                Group::Estimates,
                static fn (Record $r): string => "{$r->is->text('number')} ".(($answer = lcfirst(self::answer($r->is))) === '' ? 'answered' : "recorded as {$answer}"),
                static function (Record $r): array {
                    $r->is->leave('answer_id');

                    return [
                        new Row('Estimate', $r->is->text('number')),
                        new Row('Answer', self::answer($r->is)),
                        new Row('Date of the answer', $r->is->date('answer_date')),
                        new Row('Note', $r->is->text('note')),
                    ];
                },
                self::estimate(...),
            ),

            Action::ESTIMATE_COPIED_TO_INVOICE => new Kind(
                Group::Estimates,
                static fn (Record $r): string => "Lines of {$r->is->text('number')} copied to an invoice draft",
                static function (Record $r): array {
                    $r->is->leave('invoice_draft_id');

                    return [
                        new Row('Estimate', $r->is->text('number')),
                        new Row('Lines copied', Words::listed(array_map(strval(...), $r->is->ids('lines')))),
                    ];
                },
                self::estimate(...),
            ),
        ];
    }

    private static function draft(string $verb): Kind
    {
        return new Kind(
            Group::Estimates,
            static fn (Record $r): string => 'Estimate draft'.Words::after(' for ', $r->any()->contact('contact_id'))." {$verb}",
            static function (Record $r) use ($verb): array {
                $r->was->leave('version');
                $r->is->leave('version');
                $of = $r->any();

                return $verb === 'changed' ? [
                    ...$r->changes([
                        'For' => ['contact_id', static fn (Values $of): string => $of->contact('contact_id')],
                        'Date' => ['estimate_date', static fn (Values $of): string => $of->date('estimate_date')],
                        'Good until' => ['good_until', static fn (Values $of): string => $of->date('good_until')],
                        'Introduction' => ['introduction', static fn (Values $of): string => $of->text('introduction')],
                        'Notes' => ['notes', static fn (Values $of): string => $of->text('notes')],
                        'Terms' => ['terms', static fn (Values $of): string => $of->text('terms')],
                        'In place of' => ['replaces_estimate_id', self::replaces(...)],
                    ]),
                    ...$r->lineChanges(Words::saleFields()),
                ] : [
                    new Row('For', $of->contact('contact_id')),
                    new Row('Date', $of->date('estimate_date')),
                    new Row('Good until', $of->date('good_until')),
                    new Row('In place of', self::replaces($of)),
                    new Row('Introduction', $of->text('introduction')),
                    ...$r->lines($of, Words::saleLine(...)),
                    new Row('Notes', $of->text('notes')),
                    new Row('Terms', $of->text('terms')),
                ];
            },
            static fn (Record $r): ?Row => Words::draftNow($r, 'estimate_draft', $r->id()),
        );
    }

    private static function answer(Values $of): string
    {
        return $of->oneOf('answer', [EstimateAnswer::ACCEPTED => 'Accepted', EstimateAnswer::DECLINED => 'Declined', EstimateAnswer::WITHDRAWN => 'Withdrawn']);
    }

    private static function replaces(Values $of): string
    {
        return (string) $of->names->get('estimate', $of->whole('replaces_estimate_id'))?->number;
    }

    private static function estimate(Record $r): ?Row
    {
        return $r->link('Estimate', (string) $r->subject('estimate')?->number, 'sales.estimates.show');
    }
}
