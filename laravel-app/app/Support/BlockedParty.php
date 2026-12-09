<?php

namespace App\Support;

/**
 * Names used to probe sign-in and payments are refused everywhere.
 */
class BlockedParty
{
    public static function register()
    {
        $models = [
            \App\User::class,
            \App\Customer::class,
            \App\BeyondUser::class,
        ];
        foreach ($models as $class) {
            if (! class_exists($class)) {
                continue;
            }
            $class::creating(function ($model) {
                self::stop($model);
            });
            $class::updating(function ($model) {
                $turningOff = $model->isDirty('is_active') && ! $model->is_active;
                if ($turningOff) {
                    return;
                }
                self::stop($model);
            });
        }
    }

    public static function matches($value)
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::matches($item)) {
                    return true;
                }
            }

            return false;
        }
        $text = strtoupper((string) $value);

        return strpos($text, 'ARTX') !== false;
    }

    public static function stop($model)
    {
        $bits = [];
        foreach (['name', 'username', 'email', 'company_name', 'phone'] as $field) {
            if (isset($model->{$field})) {
                $bits[] = $model->{$field};
            }
        }
        if (self::matches($bits)) {
            abort(403, 'That name is blocked.');
        }
    }
}
