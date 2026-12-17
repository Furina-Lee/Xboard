<?php

namespace App\Support;

final class ExperimentalFeatures
{
    public static function enabled(): bool
    {
        return in_array(admin_setting('experimental_features', 0), [1, '1', true], true);
    }
}
