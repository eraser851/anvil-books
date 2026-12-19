<?php

namespace App\Models\Casts;

use App\Invoicing\Quantity;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * A decimal(14,4) quantity read and written as text with four places
 * ("2.2500") on every engine, never as a float (see App\Invoicing\Quantity).
 *
 * @implements CastsAttributes<string|null, string|null>
 */
final class QuantityCast implements CastsAttributes
{
    /** @param array<string, mixed> $attributes */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return Quantity::read($value);
    }

    /** @param array<string, mixed> $attributes */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : Quantity::normalise((string) $value);
    }
}
