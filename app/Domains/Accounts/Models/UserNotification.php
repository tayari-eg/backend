<?php

namespace App\Domains\Accounts\Models;

use App\Models\User;
use Database\Factories\UserNotificationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Translatable\HasTranslations;

/**
 * One row in a user's inbox. A row from staff has no text of its own: read it through textSource().
 */
#[Fillable(['user_id', 'type', 'title', 'body', 'data'])]
#[UseFactory(UserNotificationFactory::class)]
class UserNotification extends Model
{
    /** @use HasFactory<UserNotificationFactory> */
    use HasFactory, HasTranslations;

    /**
     * @var list<string>
     */
    public array $translatable = ['title', 'body'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'data' => 'array',
            'read_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<StaffNotification, $this>
     */
    public function staffNotification(): BelongsTo
    {
        return $this->belongsTo(StaffNotification::class);
    }

    /**
     * The model whose title and body to show. Reads the staffNotification relation.
     */
    public function textSource(): StaffNotification|self
    {
        return $this->staffNotification ?? $this;
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function unread(Builder $query): void
    {
        $query->whereNull('read_at');
    }
}
