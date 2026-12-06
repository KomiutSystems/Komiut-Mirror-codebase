<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Context;

class FirebaseToken extends Model
{
    use HasFactory;

    protected $fillable = ['firebase_token', 'platform', 'device_id', 'user_id', 'locale', 'brand'];

    protected $hidden = ['registration_key'];

    /**
     * Stamped with the app that registers the token, on every save -- a token
     * re-registered from the other app moves with it. Pushes are sent through
     * that app's Firebase project (FcmSender::brandOfToken).
     */
    protected static function booted(): void
    {
        static::saving(function (FirebaseToken $token): void {
            if (Context::has('brand')) {
                $token->brand = (string) Context::get('brand');
            }
        });
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
