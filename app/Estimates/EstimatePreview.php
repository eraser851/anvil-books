<?php

namespace App\Estimates;

/**
 * What issuing an estimate draft now would do (Estimates::preview()): the
 * draft as the server reads it, with every reason it would be refused, and the
 * number it would take. The number is not kept for it: another estimate issued
 * first takes it.
 */
final readonly class EstimatePreview
{
    public function __construct(public EstimateDraftView $view, public string $number) {}
}
