<?php

declare(strict_types=1);

namespace App\Models\Boda;

use App\Enums\Boda\ApplicationStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A rider application, made before any account exists. Keyed by (brand, phone);
 * phone is the 2547XXXXXXXX form (App\Support\Msisdn).
 */
class BodaApplication extends Model
{
    use HasUuids;
    use StampsBrand;

    /** Every item, in the order the app shows them. */
    public const ITEM_KEYS = ['face', 'plate', 'bike', 'id_front', 'licence', 'insurance'];

    /** Items that carry a photo (the plate item is the typed plate). */
    public const PHOTO_KEYS = ['face', 'bike', 'id_front', 'licence', 'insurance'];

    /** Photos only uploadable while editable (draft, or needs_fix on a fix/updated item). */
    public const CORE_PHOTO_KEYS = ['face', 'bike', 'id_front'];

    /** Documents uploadable any time until verified (not when rejected). */
    public const DOCUMENT_KEYS = ['licence', 'insurance'];

    /** Needed to submit, besides the phone. */
    public const REQUIRED_KEYS = ['plate', 'colour', 'face', 'bike', 'id_front'];

    public const COLOURS = ['black', 'red', 'blue', 'white', 'silver', 'green'];

    protected $table = 'boda_applications';

    protected $fillable = [
        'brand', 'phone', 'status', 'plate', 'colour', 'submitted_at', 'decided_at', 'decided_by',
        'decision_reason', 'reapply_count', 'user_id', 'rider_id', 'flags', 'national_id',
        'national_id_hmac', 'id_name', 'licence_number', 'licence_expires_on', 'licence_verified_at',
        'insurer', 'insurance_number', 'insurance_expires_on', 'insurance_verified_at', 'last_activity_at',
    ];

    protected $hidden = ['national_id', 'national_id_hmac'];

    protected $attributes = [
        'status' => 'draft',
        'flags' => '{}',
        'reapply_count' => 0,
    ];

    protected $casts = [
        'status' => ApplicationStatus::class,
        'flags' => 'array',
        'national_id' => 'encrypted',
        'submitted_at' => 'datetime',
        'decided_at' => 'datetime',
        'decided_by' => 'integer',
        'reapply_count' => 'integer',
        'user_id' => 'integer',
        'rider_id' => 'integer',
        'licence_expires_on' => 'date',
        'licence_verified_at' => 'datetime',
        'insurance_expires_on' => 'date',
        'insurance_verified_at' => 'datetime',
        'last_activity_at' => 'datetime',
        'terms_accepted_at' => 'datetime',
        'terms_version' => 'string',
        'safety_gear_declared_at' => 'datetime',
    ];

    /** @return HasMany<BodaApplicationItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(BodaApplicationItem::class, 'application_id');
    }

    /** @return BelongsTo<BodaRider, $this> */
    public function rider(): BelongsTo
    {
        return $this->belongsTo(BodaRider::class, 'rider_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function item(string $key): ?BodaApplicationItem
    {
        $items = $this->relationLoaded('items') ? $this->items : $this->items()->get();

        return $items->firstWhere('key', $key);
    }

    public function flag(string $name): bool
    {
        return (bool) (($this->flags ?? [])[$name] ?? false);
    }

    /** "kmfa123a" / "KMFA 123A" -> "KMFA 123A"; null if not a Kenyan boda plate. */
    public static function displayPlate(?string $plate): ?string
    {
        $p = strtoupper(trim((string) $plate));
        if (preg_match('/^K([A-Z]{3}) ?(\d{3})([A-Z])$/', $p, $m) !== 1) {
            return null;
        }

        return 'K'.$m[1].' '.$m[2].$m[3];
    }
}
