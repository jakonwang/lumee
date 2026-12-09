<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

/** A social account the merchant connected through the platform's own sign-in; lumee posts to it directly. See App\Social\Direct. */
class SocialAccount extends Model
{
    use BelongsToStore;

    public const PROVIDERS = ['meta' => ['instagram', 'facebook'], 'google' => ['youtube']];

    protected $fillable = ['provider', 'platform', 'external_id', 'name', 'username', 'picture_url', 'access_token', 'refresh_token', 'token_expires_at', 'status', 'error', 'connected_by'];

    protected $hidden = ['access_token', 'refresh_token'];

    protected function casts(): array
    {
        return ['access_token' => 'encrypted', 'refresh_token' => 'encrypted', 'token_expires_at' => 'datetime'];
    }

    /** How it shows in the publish dialog's account list (uid "direct:{id}") */
    public function uid(): string
    {
        return 'direct:'.$this->id;
    }
}
