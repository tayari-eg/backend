<?php

namespace App\Domains\Orders\Models;

use App\Domains\Orders\Enums\OrderMessageSide;
use App\Models\User;
use Database\Factories\OrderMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One text message between the business and the tayar of an order. read_at is when the other side read it.
 */
#[UseFactory(OrderMessageFactory::class)]
class OrderMessage extends Model
{
    /** @use HasFactory<OrderMessageFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'order_id' => 'integer',
            'sender_id' => 'integer',
            'sender_side' => OrderMessageSide::class,
            'read_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    /**
     * The name the other side knows the sender by: the business name, or the tayar's own name. Reads the
     * sender.businessProfile relation.
     */
    public function senderDisplayName(): string
    {
        return $this->sender_side === OrderMessageSide::Business
            ? $this->sender->businessProfile?->business_name ?? $this->sender->name
            : $this->sender->name;
    }

    /**
     * The other side's messages this side has not read.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function unreadBy(Builder $query, OrderMessageSide $reader): void
    {
        $query->where('sender_side', $reader->other())->whereNull('read_at');
    }
}
