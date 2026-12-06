<?php

namespace Ushahidi\Addons\Reporting\Export;

/**
 * Spreadsheet programs run text that starts with = + - @ (or a tab/CR) as a
 * formula. Prefix such text cells with an apostrophe so exported data cannot
 * carry one. Numbers pass through untouched.
 */
class CellSafety
{
    public static function clean($value)
    {
        if (is_string($value) && $value !== '' && strpbrk($value[0], "=+-@\t\r") !== false) {
            return "'" . $value;
        }
        return $value;
    }
}
