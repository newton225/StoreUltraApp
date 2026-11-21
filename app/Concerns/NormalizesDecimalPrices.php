<?php

namespace App\Concerns;

/**
 * Lets a price be typed with a decimal comma or point (12,5 or 12.5): the comma becomes a point
 * and the value is kept as typed. Anything that is not a number is left alone and fails validation.
 */
trait NormalizesDecimalPrices
{
    /**
     * @param  array<int, string>  $fields
     */
    protected function normalizePriceFields(array $fields): void
    {
        $normalised = [];

        foreach ($fields as $field) {
            $value = $this->normalizedPrice($this->input($field));

            if ($value !== null) {
                $normalised[$field] = $value;
            }
        }

        $this->merge($normalised);
    }

    /**
     * A quantity may also be typed as a fraction (1/15 for one roll of wire per 15 bars): it is stored as a decimal
     * with six digits.
     */
    protected function normalizedQuantity(mixed $value): ?string
    {
        if (is_string($value) && preg_match('/^\s*(\d+(?:[.,]\d+)?)\s*\/\s*(\d+(?:[.,]\d+)?)\s*$/', $value, $parts) === 1) {
            $numerator = (float) str_replace(',', '.', $parts[1]);
            $denominator = (float) str_replace(',', '.', $parts[2]);

            return $denominator > 0 ? rtrim(rtrim(number_format($numerator / $denominator, 6, '.', ''), '0'), '.') : null;
        }

        return $this->normalizedPrice($value);
    }

    protected function normalizedPrice(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $text = str_replace([' ', ','], ['', '.'], (string) $value);

        return is_numeric($text) ? $text : null;
    }
}
