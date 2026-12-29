<?php

namespace App\Domains\Accounts\Models;

use App\Domains\Accounts\Enums\NotificationAudience;
use App\Domains\Accounts\Enums\UserStatus;
use App\Domains\Accounts\Enums\VerificationStatus;
use App\Models\User;
use Database\Factories\StaffNotificationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Translatable\HasTranslations;

/**
 * A notification staff sent to one user or a group. It holds the text of every recipient's inbox row.
 */
#[Fillable(['title', 'body'])]
#[UseFactory(StaffNotificationFactory::class)]
class StaffNotification extends Model
{
    /** @use HasFactory<StaffNotificationFactory> */
    use HasFactory, HasTranslations;

    /**
     * The type of its inbox rows and pushes.
     */
    public const string TYPE = 'staff_message';

    /**
     * @var list<string>
     */
    public array $translatable = ['title', 'body'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'recipients_count' => 0,
        'last_user_id' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'audience' => NotificationAudience::class,
            'recipients_count' => 'integer',
            'last_user_id' => 'integer',
            'sent_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The one recipient of the "user" audience.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The users in the audience now, never staff or blocked users.
     *
     * @return Builder<User>
     */
    public function recipients(): Builder
    {
        $users = User::query()->customers()->where('status', UserStatus::Active);

        return match ($this->audience) {
            NotificationAudience::User => $users->whereKey($this->user_id),
            NotificationAudience::Businesses => $users->whereHas('businessProfile', fn (Builder $profiles) => $profiles->where('verification_status', VerificationStatus::Approved)),
            NotificationAudience::Tayars => $users->whereHas('tayarProfile', fn (Builder $profiles) => $profiles->approved()),
            NotificationAudience::All => $users,
        };
    }
}
