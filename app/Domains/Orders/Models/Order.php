<?php

namespace App\Domains\Orders\Models;

use App\Domains\Accounts\Data\PhoneNumber;
use App\Domains\Catalog\Models\Category;
use App\Domains\Catalog\Models\Mode;
use App\Domains\Orders\Enums\OrderCanceller;
use App\Domains\Orders\Enums\OrderMessageSide;
use App\Domains\Orders\Enums\OrderStatus;
use App\Domains\Orders\Enums\ReceiverCode;
use App\Domains\Orders\Enums\ShippingPaidBy;
use App\Domains\Tayars\Models\TayarWorkSession;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use LogicException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Collections\MediaCollection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * One pickup and one drop-off. The fee columns are a snapshot of the pricing at creation. The receiver's delivery and
 * refusal codes exist only as hashes, hidden from every serialization.
 */
#[Fillable([
    'idempotency_key', 'category_id', 'mode_id', 'details',
    'pickup_address', 'pickup_lat', 'pickup_lng', 'pickup_contact_phone',
    'dropoff_address', 'dropoff_lat', 'dropoff_lng',
    'receiver_name', 'receiver_phone', 'receiver_user_id',
    'goods_value', 'shipping_paid_by', 'amount_to_collect',
    'distance_km', 'base_fare', 'price_per_km', 'distance_fare', 'minimum_fare', 'food_extra',
    'shipping_fee', 'tayar_share_percent', 'tayar_earning', 'platform_fee',
])]
#[Hidden(['delivery_code_hash', 'refusal_code_hash'])]
#[UseFactory(OrderFactory::class)]
class Order extends Model implements HasMedia
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory, InteractsWithMedia, SoftDeletes;

    public const string PICKUP_PHOTOS = 'pickup_photos';

    public const int MAX_PICKUP_PHOTOS = 4;

    /**
     * Base62 characters for the receiver's tracking link: about 238 bits, so it can't be guessed.
     */
    public const int TRACKING_TOKEN_LENGTH = 40;

    public const string CODE_PREFIX = 'TY-';

    /**
     * No 0/O or 1/I, so a code read out on the phone is not misheard.
     */
    private const string CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const int CODE_LENGTH = 6;

    public const string CODE_REGEX = '/^'.self::CODE_PREFIX.'['.self::CODE_ALPHABET.']{'.self::CODE_LENGTH.'}$/';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'cancel_fee' => '0.00',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sender_id' => 'integer',
            'category_id' => 'integer',
            'mode_id' => 'integer',
            'receiver_user_id' => 'integer',
            'tayar_id' => 'integer',
            'work_session_id' => 'integer',
            'pickup_lat' => 'decimal:7',
            'pickup_lng' => 'decimal:7',
            'dropoff_lat' => 'decimal:7',
            'dropoff_lng' => 'decimal:7',
            'goods_value' => 'decimal:2',
            'shipping_paid_by' => ShippingPaidBy::class,
            'amount_to_collect' => 'decimal:2',
            'distance_km' => 'decimal:2',
            'base_fare' => 'decimal:2',
            'price_per_km' => 'decimal:2',
            'distance_fare' => 'decimal:2',
            'minimum_fare' => 'decimal:2',
            'food_extra' => 'decimal:2',
            'shipping_fee' => 'decimal:2',
            'tayar_share_percent' => 'decimal:2',
            'tayar_earning' => 'decimal:2',
            'platform_fee' => 'decimal:2',
            'status' => OrderStatus::class,
            'price_accepted_at' => 'datetime',
            'accepted_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cancelled_by' => 'integer',
            'cancel_reason_id' => 'integer',
            'code_attempts' => 'integer',
            'codes_sent_at' => 'datetime',
            'codes_expire_at' => 'datetime',
            'whatsapp_sent_at' => 'datetime',
            'picked_up_at' => 'datetime',
            'receiver_confirmed_at' => 'datetime',
            'delivered_at' => 'datetime',
            'not_delivered_at' => 'datetime',
            'not_delivered_reason_id' => 'integer',
            'cancel_fee' => 'decimal:2',
            'cancel_fee_owed_to_tayar_id' => 'integer',
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::PICKUP_PHOTOS)->useDisk(config('tayari.media.private_disk'));
    }

    /**
     * The pickup photos, each pointing back to this order, so MediaPolicy decides on it without a query per photo.
     *
     * @return MediaCollection<int, Media>
     */
    public function pickupPhotos(): MediaCollection
    {
        return $this->getMedia(self::PICKUP_PHOTOS)->each(fn (Media $media): Media => $media->setRelation('model', $this));
    }

    /**
     * Moves the order to the next status with its columns, and writes the history row with where the tayar was. Call it
     * on the locked row, inside the caller's transaction.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws LogicException when OrderStatus doesn't allow the move
     */
    public function moveTo(OrderStatus $next, array $attributes, ?int $changedBy, ?string $note = null, ?float $lat = null, ?float $lng = null): void
    {
        if (! $this->status->canTransitionTo($next)) {
            throw new LogicException("Order {$this->id} can't move from {$this->status->value} to {$next->value}.");
        }

        $from = $this->status;
        $this->forceFill(['status' => $next, ...$attributes])->save();

        $this->statusHistories()->create([
            'from_status' => $from,
            'to_status' => $next,
            'changed_by' => $changedBy,
            'note' => $note,
            'lat' => $lat,
            'lng' => $lng,
        ]);
    }

    public static function newTrackingToken(): string
    {
        return Str::random(self::TRACKING_TOKEN_LENGTH);
    }

    /**
     * The receiver's tracking page on the website.
     */
    public function trackingUrl(): string
    {
        return str_replace('{token}', (string) $this->tracking_token, config('tayari.tracking.url'));
    }

    /**
     * Why the receiver's codes can't be checked now, as an orders.* message key, or null when they can.
     */
    public function receiverCodesProblem(): ?string
    {
        return match (true) {
            $this->delivery_code_hash === null || $this->refusal_code_hash === null => 'codes_not_sent',
            $this->code_attempts >= config()->integer('tayari.tracking.code_max_attempts') => 'codes_locked',
            $this->codes_expire_at === null || $this->codes_expire_at->isPast() => 'codes_expired',
            default => null,
        };
    }

    public function matchesReceiverCode(ReceiverCode $code, #[\SensitiveParameter] string $plainCode): bool
    {
        return Hash::check($plainCode, (string) $this->getAttribute($code->hashColumn()));
    }

    public function codeAttemptsLeft(): int
    {
        return max(0, config()->integer('tayari.tracking.code_max_attempts') - $this->code_attempts);
    }

    public static function newCode(): string
    {
        $code = '';

        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
        }

        return self::CODE_PREFIX.$code;
    }

    /**
     * A code as people type it (any case, spaces, with or without the prefix or its dash) in its stored form, or null
     * when it can't be an order code.
     */
    public static function normalizeCode(mixed $input): ?string
    {
        if (! is_string($input)) {
            return null;
        }

        $typed = strtoupper(preg_replace('/\s+/u', '', PhoneNumber::westernDigits($input)) ?? '');
        $prefix = rtrim(self::CODE_PREFIX, '-');

        if (preg_match('/^(?:'.$prefix.'-?)?(['.self::CODE_ALPHABET.']{'.self::CODE_LENGTH.'})$/', $typed, $matches) !== 1) {
            return null;
        }

        return self::CODE_PREFIX.$matches[1];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function receiverUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'receiver_user_id');
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<Mode, $this>
     */
    public function mode(): BelongsTo
    {
        return $this->belongsTo(Mode::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * @return BelongsTo<OrderReason, $this>
     */
    public function cancelReason(): BelongsTo
    {
        return $this->belongsTo(OrderReason::class, 'cancel_reason_id');
    }

    /**
     * @return HasMany<OrderStatusHistory, $this>
     */
    public function statusHistories(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->orderBy('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function tayar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tayar_id');
    }

    /**
     * @return BelongsTo<TayarWorkSession, $this>
     */
    public function workSession(): BelongsTo
    {
        return $this->belongsTo(TayarWorkSession::class);
    }

    /**
     * @return HasMany<OrderOffer, $this>
     */
    public function offers(): HasMany
    {
        return $this->hasMany(OrderOffer::class);
    }

    /**
     * @return HasMany<OrderRating, $this>
     */
    public function ratings(): HasMany
    {
        return $this->hasMany(OrderRating::class);
    }

    /**
     * @return HasMany<OrderMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(OrderMessage::class);
    }

    /**
     * The business and the tayar can write to each other from the accept until the order ends.
     */
    public function isChatOpen(): bool
    {
        return $this->tayar_id !== null && in_array($this->status, OrderStatus::withTayarCases(), true);
    }

    /**
     * Sets unread_messages_count, as withUnreadMessagesCount() does for a list.
     */
    public function loadUnreadMessagesCount(OrderMessageSide $reader): static
    {
        return $this->loadCount(self::unreadMessagesCount($reader));
    }

    /**
     * @return array<string, Closure>
     */
    private static function unreadMessagesCount(OrderMessageSide $reader): array
    {
        return ['messages as unread_messages_count' => fn (Builder $messages) => $messages->unreadBy($reader)];
    }

    /**
     * @return BelongsTo<OrderReason, $this>
     */
    public function notDeliveredReason(): BelongsTo
    {
        return $this->belongsTo(OrderReason::class, 'not_delivered_reason_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cancelFeeOwedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancel_fee_owed_to_tayar_id');
    }

    /**
     * Until when the sender cancels an accepted order for free; null when the order is not accepted (pending).
     */
    public function freeCancelUntil(): ?CarbonImmutable
    {
        if ($this->status !== OrderStatus::Pending || $this->accepted_at === null) {
            return null;
        }

        return $this->accepted_at->toImmutable()->addSeconds(config()->integer('tayari.matching.free_cancel_seconds'));
    }

    /**
     * What the sender owes the tayar for cancelling at that moment: nothing before a tayar accepts or within the free
     * period (its last second included), then tayari.matching.cancel_fee, at most the shipping fee.
     */
    public function senderCancelFeeAt(CarbonInterface $moment): BigDecimal
    {
        $freeUntil = $this->freeCancelUntil();

        if ($freeUntil === null || $moment->lte($freeUntil)) {
            return BigDecimal::zero()->toScale(2);
        }

        return BigDecimal::min(BigDecimal::of((string) config('tayari.matching.cancel_fee')), BigDecimal::of($this->shipping_fee))->toScale(2, RoundingMode::HalfUp);
    }

    public function canBeCancelledBy(OrderCanceller $canceller): bool
    {
        return $this->status->canBeCancelledBy($canceller);
    }

    /**
     * Who cancelled the order: nobody (null) while it is not cancelled; no cancelled_by means the system.
     */
    public function cancelledByType(): ?OrderCanceller
    {
        if ($this->status !== OrderStatus::Cancelled) {
            return null;
        }

        return match ($this->cancelled_by) {
            null => OrderCanceller::System,
            $this->sender_id => OrderCanceller::Sender,
            default => OrderCanceller::Staff,
        };
    }

    /**
     * Until when the business and the tayar can rate each other or change their rating (tayari.ratings.window_hours
     * after delivery); null for an order that can't be rated.
     */
    public function ratingEndsAt(): ?CarbonImmutable
    {
        if (! $this->status->canBeRated() || $this->delivered_at === null) {
            return null;
        }

        return $this->delivered_at->toImmutable()->addHours(config()->integer('tayari.ratings.window_hours'));
    }

    /**
     * Why the order can't be rated at that moment, as an orders.* message key, or null when it can: delivered, within the
     * rating window, and sent by a business (individual senders are rated later). Reads the sender relation.
     */
    public function ratingProblemAt(CarbonInterface $moment): ?string
    {
        $endsAt = $this->ratingEndsAt();

        return match (true) {
            $endsAt === null => 'rating_not_delivered',
            $moment->gte($endsAt) => 'rating_closed',
            ! $this->sender->isBusiness() => 'rating_business_only',
            default => null,
        };
    }

    public function canBeRatedNow(): bool
    {
        return $this->ratingProblemAt(now()) === null;
    }

    /**
     * When the system stops looking for a tayar and cancels the order (tayari.matching.search_timeout_minutes).
     */
    public function searchEndsAt(): CarbonImmutable
    {
        return $this->price_accepted_at->toImmutable()->addMinutes(config()->integer('tayari.matching.search_timeout_minutes'));
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withUnreadMessagesCount(Builder $query, OrderMessageSide $reader): void
    {
        $query->withCount(self::unreadMessagesCount($reader));
    }

    /**
     * @param  Builder<self>  $query
     * @param  list<OrderStatus>  $statuses
     */
    #[Scope]
    protected function whereStatusIn(Builder $query, array $statuses): void
    {
        $query->whereIn('status', array_map(fn (OrderStatus $status): string => $status->value, $statuses));
    }
}
