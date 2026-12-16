<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The main colour sits behind white text on the menu and buttons, so it needs a
 * contrast of at least 4.5 to 1 with white (WCAG AA).
 */
class ReadableWithWhiteText implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $channels = array_map(function (string $pair) {
            $c = hexdec($pair) / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, str_split(ltrim((string) $value, '#'), 2));

        $luminance = 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];

        if (1.05 / ($luminance + 0.05) < 4.5) {
            $fail('Choose a darker main colour, so that white text on it stays readable.');
        }
    }
}
