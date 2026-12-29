<?php

namespace App\Http\Requests\Concerns;

use App\Domains\Orders\Models\OrderMessage;
use Closure;
use Illuminate\Pagination\Cursor;
use Illuminate\Validation\Rule;

trait ValidatesOrderMessages
{
    use PaginatesResults;

    /**
     * @return array<string, mixed>
     */
    protected function listMessagesRules(): array
    {
        return [
            'after_id' => ['sometimes', 'integer', 'min:0', 'prohibits:cursor'],
            'cursor' => ['bail', 'sometimes', 'string', 'max:1000', $this->messageCursorRule()],
            ...$this->paginationRules(),
        ];
    }

    /**
     * The paginator takes a broken cursor for no cursor, and fails on one without the id the list is sorted by.
     */
    private function messageCursorRule(): Closure
    {
        return function (string $attribute, string $value, Closure $fail): void {
            $cursor = Cursor::fromEncoded($value)?->toArray();
            $id = $cursor['id'] ?? null;

            if (! (is_int($id) || is_string($id)) || filter_var($id, FILTER_VALIDATE_INT) === false) {
                $fail('validation.regex')->translate();
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function sendMessageRules(): array
    {
        return [
            'body' => ['required', 'string', 'max:'.config('tayari.chat.message_max_length')],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function readMessagesRules(): array
    {
        return [
            'last_message_id' => ['required', 'integer', Rule::exists(OrderMessage::class, 'id')->where('order_id', $this->route('order')->id)],
        ];
    }

    public function afterId(): ?int
    {
        $afterId = $this->validated('after_id');

        return $afterId === null ? null : (int) $afterId;
    }

    /**
     * Null when the client didn't send per_page: the default differs between the two ways to list.
     */
    public function requestedPerPage(): ?int
    {
        return $this->validated('per_page') === null ? null : $this->perPage();
    }

    public function body(): string
    {
        return (string) $this->validated('body');
    }

    public function idempotencyKey(): string
    {
        return strtolower((string) $this->validated('idempotency_key'));
    }

    public function lastMessageId(): int
    {
        return (int) $this->validated('last_message_id');
    }
}
