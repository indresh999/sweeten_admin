<?php

namespace App\Services;

use Illuminate\Http\Request;

class CustomerIdentity
{
    public static function enforce(Request $request, ?int $pathUserId = null): int
    {
        abort_unless($request->user(), 401, 'Unauthenticated.');
        $id = (int) $request->user()->id;
        abort_if(($pathUserId !== null && $pathUserId !== $id)
            || ($request->has('user_id') && (string) $request->input('user_id') !== (string) $id), 403, 'Forbidden.');
        $request->merge(['user_id' => $id]);
        return $id;
    }
}
