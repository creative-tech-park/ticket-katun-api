<?php

namespace App\Jobs;

use App\Models\Admin;
use App\Models\Refund;
use App\Services\RefundService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pays one refund of a cancelled event. One job per order, so thousands of refunds never depend on a
 * single web request. Never retried by itself: when bKash gives no clear answer the refund stays
 * "requested" in Admin → Finance and a person decides, which rules out paying it twice.
 */
class ExecuteRefund implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 50;

    public function __construct(public int $refundId, public string $adminId) {}

    public function handle(RefundService $refunds): void
    {
        $refund = Refund::query()->find($this->refundId);
        $admin = Admin::query()->find($this->adminId);
        if (! $refund || ! $admin || ! in_array($refund->status, ['requested', 'approved'], true)) {
            return;
        }
        try {
            $refunds->execute($refund, $admin);
        } catch (Throwable $e) {
            Log::warning('Refund left for finance', ['refund' => $refund->id, 'reason' => $e->getMessage()]);
        }
    }
}
