<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'channels'])]
class NotificationPreference extends Model
{
    public const CHANNELS = ['email', 'in_app', 'web_push'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function allows(string $channel, string $category, bool $transactional): bool
    {
        if (! in_array($channel, self::CHANNELS, true)) {
            return false;
        }

        $value = data_get($this->channels ?? [], "{$channel}.{$category}");

        return $value === null ? $transactional : (bool) $value;
    }

    protected function casts(): array
    {
        return ['channels' => 'array'];
    }
}
