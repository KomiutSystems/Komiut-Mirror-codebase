<?php

declare(strict_types=1);

namespace App\Models\Boda;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An applicant's bearer token: only the sha256 of `bap_...` is stored. */
class BodaApplicantToken extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'boda_applicant_tokens';

    protected $fillable = ['application_id', 'token_hash', 'expires_at', 'last_used_at', 'revoked_at'];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'expires_at' => 'datetime',
        'last_used_at' => 'datetime',
        'revoked_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    /** @return BelongsTo<BodaApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(BodaApplication::class, 'application_id');
    }
}
