<?php

namespace App\Jobs;

use App\Domains\Accounts\Actions\SendStaffNotificationChunkAction;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One chunk of a staff notification; it queues the next one. How far the send got is in the database, not in the job,
 * so it is safe to run again.
 */
class SendStaffNotificationChunk implements ShouldQueue
{
    use Queueable;

    /**
     * Worked after the default queue, so a large send never delays order pushes and receiver codes.
     */
    public const string QUEUE = 'notifications';

    public int $tries = 3;

    /**
     * Below the queue's retry_after (90 seconds), so a slow chunk is never picked up twice at once.
     */
    public int $timeout = 60;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 60];

    public function __construct(public int $staffNotificationId, public int $maxUserId)
    {
        $this->onQueue(self::QUEUE);
    }

    public function handle(SendStaffNotificationChunkAction $sendChunk): void
    {
        $sendChunk->handle($this->staffNotificationId, $this->maxUserId);
    }
}
