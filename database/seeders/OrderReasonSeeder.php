<?php

namespace Database\Seeders;

use App\Domains\Orders\Enums\OrderReasonType;
use App\Domains\Orders\Models\OrderReason;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class OrderReasonSeeder extends Seeder
{
    /**
     * @var list<array{ar: string, en: string}>
     */
    private const array CANCEL_REASONS = [
        ['ar' => 'لم أعد أحتاج الطلب', 'en' => 'I no longer need the order'],
        ['ar' => 'بيانات أو عنوان غير صحيح', 'en' => 'Wrong details or address'],
        ['ar' => 'المستلم غير متاح', 'en' => 'The receiver is not available'],
        ['ar' => 'الانتظار طويل', 'en' => 'Waiting too long for a tayar'],
        ['ar' => 'سبب آخر', 'en' => 'Other'],
    ];

    /**
     * @var list<array{ar: string, en: string}>
     */
    private const array NOT_DELIVERED_REASONS = [
        ['ar' => 'المستلم رفض الطلب', 'en' => 'The receiver refused the order'],
        ['ar' => 'الطلب تالف', 'en' => 'The items are damaged'],
        ['ar' => 'الطلب غير مطابق', 'en' => 'Not what the receiver ordered'],
        ['ar' => 'لا يمكن الوصول للمستلم', 'en' => 'The receiver can\'t be reached'],
        ['ar' => 'سبب آخر', 'en' => 'Other'],
    ];

    /**
     * Only fills an empty table, so reasons staff edited or deleted stay that way.
     */
    public function run(): void
    {
        if (OrderReason::query()->exists()) {
            return;
        }

        // All or nothing: a half-filled table would be skipped by every later run.
        DB::transaction(function (): void {
            $this->seedReasons(OrderReasonType::Cancel, self::CANCEL_REASONS);
            $this->seedReasons(OrderReasonType::NotDelivered, self::NOT_DELIVERED_REASONS);
        });
    }

    /**
     * @param  list<array{ar: string, en: string}>  $names
     */
    private function seedReasons(OrderReasonType $type, array $names): void
    {
        foreach ($names as $index => $name) {
            OrderReason::query()->create([
                'type' => $type,
                'name' => $name,
                'is_active' => true,
                'sort_order' => $index + 1,
            ]);
        }
    }
}
