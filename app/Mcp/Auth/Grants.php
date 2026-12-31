<?php

declare(strict_types=1);

namespace App\Mcp\Auth;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Client;

final class Grants
{
    // Serialize exchange, rotation and revocation for our single private client.
    /**
     * @template T
     *
     * @param Closure(): T $operation
     * @return T
     */
    public static function locked(Closure $operation): mixed
    {
        return DB::transaction(function () use ($operation) {
            $client = Client::query()->whereKey(config('finance-mcp.client_id'))
                ->where('revoked', false)->lockForUpdate()->first();
            abort_unless($client !== null && $client->confidential(), 403);

            return $operation();
        });
    }

    public static function revoke(User $user): void
    {
        self::locked(function () use ($user): void {
            $owner = ['user_id' => $user->id, 'client_id' => config('finance-mcp.client_id')];
            $tokens = DB::table('oauth_access_tokens')->where($owner);
            DB::table('oauth_refresh_tokens')->whereIn('access_token_id', (clone $tokens)->select('id'))
                ->update(['revoked' => true]);
            $tokens->update(['revoked' => true]);
            DB::table('oauth_auth_codes')->where($owner)->update(['revoked' => true]);
        });
    }
}
