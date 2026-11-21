<?php

namespace App\Actions\Purchases;

use App\Exceptions\InvalidPayment;
use App\Models\AuditLog;
use App\Models\ShopPayment;
use App\Models\User;
use App\Support\UploadedFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class AttachShopPaymentInvoice
{
    public function __construct(private readonly UploadedFiles $uploads) {}

    /**
     * Add the shop's invoice to a payment recorded without one. A payment keeps its first invoice: it is never
     * replaced.
     *
     * @throws InvalidPayment when the payment already has an invoice or the file cannot be kept
     */
    public function handle(ShopPayment $payment, UploadedFile $invoice, ?User $user = null): ShopPayment
    {
        if ($payment->invoice_path !== null) {
            throw new InvalidPayment('invoice', 'purchases.errors.invoice_exists');
        }

        try {
            $path = $this->uploads->store($invoice, 'shop-payments');
        } catch (RuntimeException) {
            throw new InvalidPayment('invoice', 'purchases.errors.invoice_unreadable');
        }

        try {
            $payment->invoice_path = $path;
            $payment->save();
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);

            throw $exception;
        }

        AuditLog::record('shop_payment.invoice_attached', $payment, [], [
            'shop_id' => $payment->shop_id,
            'amount' => $payment->amount,
        ], $user);

        return $payment;
    }
}
