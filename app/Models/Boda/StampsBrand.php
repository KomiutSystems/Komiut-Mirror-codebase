<?php

declare(strict_types=1);

namespace App\Models\Boda;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Context;

/**
 * Stamps `brand` from the request Context on create. No BrandScope: boda reads
 * are by user id or explicit brand, and jobs/console run with no Context.
 */
trait StampsBrand
{
    public static function bootStampsBrand(): void
    {
        static::creating(function (Model $model): void {
            if (empty($model->getAttribute('brand')) && Context::has('brand')) {
                $model->setAttribute('brand', (string) Context::get('brand'));
            }
        });
    }
}
