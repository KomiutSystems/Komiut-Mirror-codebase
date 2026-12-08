<?php

declare(strict_types=1);

namespace App\Models\Boda;

use Illuminate\Database\Eloquent\Model;

/** A user's emergency contact (one list per user, both roles). phone is +2547/+2541 and 8 digits. */
class BodaSafetyContact extends Model
{
    protected $table = 'boda_safety_contacts';

    protected $fillable = ['user_id', 'name', 'phone'];

    protected $casts = [
        'user_id' => 'integer',
    ];

    /** @return array{id: int, name: string, phone: string} */
    public function view(): array
    {
        return ['id' => (int) $this->id, 'name' => (string) $this->name, 'phone' => (string) $this->phone];
    }
}
