<?php

namespace App\Http\Controllers;

use App\Actions\Purchases\AttachShopPaymentInvoice;
use App\Actions\Purchases\RecordShopPayment;
use App\Exceptions\InvalidPayment;
use App\Http\Requests\AttachShopPaymentInvoiceRequest;
use App\Http\Requests\StoreShopPaymentRequest;
use App\Models\AuditLog;
use App\Models\PaymentMethod;
use App\Models\PurchaseOrder;
use App\Models\Shop;
use App\Models\ShopPayment;
use App\Support\UploadedFiles;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ShopPaymentController extends Controller
{
    /**
     * Record a payment made to a shop, or money given back by it.
     */
    public function store(StoreShopPaymentRequest $request, Shop $shop, RecordShopPayment $record): RedirectResponse
    {
        try {
            $record->handle(
                shop: $shop,
                kind: $request->validated('kind'),
                amount: (int) $request->validated('amount'),
                method: PaymentMethod::findOrFail($request->integer('payment_method_id')),
                reference: $request->validated('reference'),
                paidOn: CarbonImmutable::parse($request->validated('paid_on')),
                user: $request->user(),
                purchase: $request->filled('purchase_order_id') ? PurchaseOrder::findOrFail($request->integer('purchase_order_id')) : null,
                notes: $request->validated('notes'),
                invoice: $request->file('invoice'),
            );
        } catch (InvalidPayment $exception) {
            return back()->withErrors([$exception->field => __($exception->messageKey, $exception->params)])->withInput();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('purchases.payment_recorded')]);

        return back();
    }

    /**
     * Add the shop's invoice to a payment recorded without one.
     */
    public function attachInvoice(AttachShopPaymentInvoiceRequest $request, ShopPayment $shopPayment, AttachShopPaymentInvoice $attach): RedirectResponse
    {
        try {
            $attach->handle($shopPayment, $request->file('invoice'), $request->user());
        } catch (InvalidPayment $exception) {
            return back()->withErrors([$exception->field => __($exception->messageKey)]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('purchases.invoice.attached')]);

        return back();
    }

    /**
     * Open the invoice of a payment to a shop. It is private and every opening is traced.
     */
    public function invoice(ShopPayment $shopPayment, UploadedFiles $files): StreamedResponse
    {
        abort_if($shopPayment->invoice_path === null, 404);

        AuditLog::record('shop_payment.invoice_opened', $shopPayment, [], ['amount' => $shopPayment->amount]);

        return $files->response($shopPayment->invoice_path);
    }
}
