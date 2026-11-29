<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A Steam friend the sync has seen (§0.2 tier, APP_KEY-encrypted at rest; steam_user_id_hash is the lookup key).
 *
 * status: 'pending' = waiting for the owner, 'created' = they have a connection, 'dismissed' = the owner chose
 * not to add them, 'lookup' = asked about by id from a connection and not (yet) a friend. avatar_url is a Steam CDN image URL (see SteamClient::safeAvatar).
 *
 * @property string $id
 * @property string $user_id
 * @property string $steam_user_id_hash
 * @property string $steam_user_id
 * @property string|null $persona_name
 * @property string|null $avatar_url
 * @property Carbon|null $friend_since
 * @property string $status
 * @property Carbon|null $synced_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $user
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SteamFriend newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SteamFriend newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SteamFriend query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SteamFriend whereAvatarUrl($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SteamFriend whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SteamFriend whereFriendSince($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SteamFriend whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SteamFriend wherePersonaName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SteamFriend whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SteamFriend whereSteamUserId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SteamFriend whereSteamUserIdHash($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SteamFriend whereSyncedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SteamFriend whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SteamFriend whereUserId($value)
 *
 * @mixin \Eloquent
 */
class SteamFriend extends Model
{
    use HasUuids;

    public const PENDING = 'pending';

    public const CREATED = 'created';

    public const DISMISSED = 'dismissed';

    /** Looked up by id from a connection (not on the friends list): never offered as a pending friend. */
    public const LOOKUP = 'lookup';

    protected $fillable = [
        'user_id',
        'steam_user_id_hash',
        'steam_user_id',
        'persona_name',
        'avatar_url',
        'friend_since',
        'status',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'steam_user_id' => 'encrypted',
            'persona_name' => 'encrypted',
            'avatar_url' => 'encrypted',
            'friend_since' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
