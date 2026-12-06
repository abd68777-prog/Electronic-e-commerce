<?php

namespace Database\Factories;

use App\Enums\ReceiptStatus;
use App\Models\Order;
use App\Models\PaymentReceipt;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaymentReceipt>
 */
class PaymentReceiptFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'path' => 'receipts/'.fake()->uuid().'.jpg',
            'status' => ReceiptStatus::Pending,
        ];
    }
}
