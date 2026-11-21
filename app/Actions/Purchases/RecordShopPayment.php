<?php

namespace App\Actions\Purchases;

use App\Exceptions\InvalidPayment;
use App\Models\AuditLog;
use App\Models\PaymentMethod;
use App\Models\PurchaseOrder;
use App\Models\Shop;
use App\Models\ShopPayment;
use App\Models\User;
use App\Support\UploadedFiles;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class RecordShopPayment
{
    public function __construct(private readonly UploadedFiles $uploads) {}

    /**
     * Record money paid to a shop, or given back by it (never more than what was paid).
     *
     * @throws InvalidPayment when the refund is more than what was paid
     */
    public function handle(
        Shop $shop,
        string $kind,
        int $amount,
        PaymentMethod $method,
        ?string $reference,
        CarbonInterface $paidOn,
        ?User $user = null,
        ?PurchaseOrder $purchase = null,
        ?string $notes = null,
        ?UploadedFile $invoice = null,
    ): ShopPayment {
        if ($kind === ShopPayment::KIND_REFUND && $amount > $shop->netPaid()) {
            throw new InvalidPayment('amount', 'purchases.errors.refund_too_high');
        }

        try {
            $invoicePath = $invoice === null ? null : $this->uploads->store($invoice, 'shop-payments');
        } catch (RuntimeException) {
            throw new InvalidPayment('invoice', 'purchases.errors.invoice_unreadable');
        }

        try {
            return $this->write($shop, $kind, $amount, $method, $reference, $paidOn, $user, $purchase, $notes, $invoicePath);
        } catch (\Throwable $exception) {
            if ($invoicePath !== null) {
                Storage::disk('local')->delete($invoicePath);
            }

            throw $exception;
        }
    }

    private function write(Shop $shop, string $kind, int $amount, PaymentMethod $method, ?string $reference, CarbonInterface $paidOn, ?User $user, ?PurchaseOrder $purchase, ?string $notes, ?string $invoicePath): ShopPayment
    {
        return DB::transaction(function () use ($shop, $kind, $amount, $method, $reference, $paidOn, $user, $purchase, $notes, $invoicePath): ShopPayment {
            if ($kind === ShopPayment::KIND_REFUND && $amount > $shop->netPaid()) {
                throw new InvalidPayment('amount', 'purchases.errors.refund_too_high');
            }

            if ($kind === ShopPayment::KIND_PAYMENT && $purchase !== null) {
                // Under a lock, so that two payments recorded at the same time cannot both pass.
                $locked = PurchaseOrder::query()->lockForUpdate()->findOrFail($purchase->id);
                $paid = $locked->netPaid();
                $due = $locked->amountDue();

                if ($paid + $amount > $due) {
                    throw new InvalidPayment('amount', 'purchases.errors.payment_too_high', [
                        'paid' => number_format($paid, 0, ',', "\u{202F}"),
                        'due' => number_format($due, 0, ',', "\u{202F}"),
                        'remaining' => number_format(max(0, $due - $paid), 0, ',', "\u{202F}"),
                    ]);
                }
            }

            $payment = ShopPayment::create([
                'shop_id' => $shop->id,
                'purchase_order_id' => $purchase?->id,
                'kind' => $kind,
                'amount' => $amount,
                'payment_method_id' => $method->id,
                'reference' => $reference,
                'paid_on' => $paidOn->toDateString(),
                'paid_by' => $user?->id,
                'notes' => $notes,
                'invoice_path' => $invoicePath,
            ]);

            AuditLog::record('shop_payment.recorded', $payment, [], [
                'shop_id' => $shop->id,
                'purchase_order_id' => $purchase?->id,
                'kind' => $kind,
                'amount' => $amount,
                'method' => $method->code,
                'has_invoice' => $invoicePath !== null,
            ], $user);

            return $payment;
        });
    }
}
