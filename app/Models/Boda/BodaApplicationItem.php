<?php

declare(strict_types=1);

namespace App\Models\Boda;

use App\Enums\Boda\ItemState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One reviewable part of an application: a photo, or the typed plate. file_path is on disk boda_kyc. */
class BodaApplicationItem extends Model
{
    protected $table = 'boda_application_items';

    protected $fillable = [
        'application_id', 'key', 'state', 'reason_en', 'reason_sw', 'file_path',
        'uploaded_at', 'reviewed_by', 'reviewed_at',
    ];

    protected $hidden = ['file_path'];

    protected $attributes = ['state' => 'missing'];

    protected $casts = [
        'state' => ItemState::class,
        'uploaded_at' => 'datetime',
        'reviewed_by' => 'integer',
        'reviewed_at' => 'datetime',
    ];

    /** @return BelongsTo<BodaApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(BodaApplication::class, 'application_id');
    }

    public function hasFile(): bool
    {
        return $this->file_path !== null && $this->file_path !== '';
    }
}
