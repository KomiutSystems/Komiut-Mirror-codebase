<?php

declare(strict_types=1);

namespace App\Services\Boda\Safety;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The language of a share or SOS text: Accept-Language, else the user's newest device of that role. */
final class SafetyLocale
{
    public static function for(Request $request, int $userId, string $role): string
    {
        $header = strtolower(trim((string) $request->header('Accept-Language', '')));
        if ($header !== '') {
            return str_starts_with($header, 'sw') ? 'sw' : 'en';
        }

        $locale = DB::table('firebase_tokens')
            ->where('user_id', $userId)
            ->where(fn ($q) => $q->where('role', $role)->orWhereNull('role'))
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->value('locale');

        return str_starts_with(strtolower((string) $locale), 'sw') ? 'sw' : 'en';
    }
}
