<?php

namespace MercadoPagoFluentCart\Confirmations;

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Helpers\StatusHelper;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Modules\Subscriptions\Services\SubscriptionService;
use FluentCart\App\Services\DateTime\DateTime;
use FluentCart\Framework\Support\Arr;
use MercadoPagoFluentCart\API\MercadoPagoAPI;


if (!defined('ABSPATH')) {
    exit;
}

class MercadoPagoConfirmations
{
    public function init()
    {
        // Register AJAX handlers for payment confirmation (after payment is processed)
        add_action('wp_ajax_nopriv_fluent_cart_confirm_mercadopago_payment_onetime', [$this, 'confirmMercadoPagoSinglePayment']);
        add_action('wp_ajax_fluent_cart_confirm_mercadopago_payment_onetime', [$this, 'confirmMercadoPagoSinglePayment']);

    }

    public function confirmMercadoPagoSinglePayment()
    {
        if (isset($_REQUEST['mercadopago_fct_nonce'])) {
            $nonce = sanitize_text_field(wp_unslash($_REQUEST['mercadopago_fct_nonce']));
            if (!wp_verify_nonce($nonce, 'mercadopago_fct_nonce')) {
                $this->confirmationFailed(400);
            }
        } else {
           $this->confirmationFailed(400);
        }

        $paymentId = isset($_REQUEST['payment_id']) ? sanitize_text_field(wp_unslash($_REQUEST['payment_id'])) : '';
        $transactionHash = isset($_REQUEST['transaction_hash']) ? sanitize_text_field(wp_unslash($_REQUEST['transaction_hash'])) : '';

        $verified = $this->verifyConfirmation($paymentId, $transactionHash);

        if (is_wp_error($verified)) {
            $this->confirmationFailed(Arr::get((array) $verified->get_error_data(), 'status', 400));
        }

        $transactionModel = $verified['transaction'];
        $payment = $verified['payment'];

        $paymentStatus = Arr::get($payment, 'status');

        if ($this->isPaidStatus($payment)) {
            $billingInfo = [
                'type'                => Arr::get($payment, 'payment_type_id', 'card'),
                'last4'               => Arr::get($payment, 'card.last_four_digits'),
                'brand'               => Arr::get($payment, 'payment_method_id'),
                'payment_method_id'   => Arr::get($payment, 'payment_method_id'),
                'payment_method_type' => Arr::get($payment, 'payment_type_id'),
            ];

            $this->confirmPaymentSuccessByCharge($transactionModel, [
                'vendor_charge_id' => $paymentId,
                'charge'           => $payment,
                'billing_info'     => $billingInfo
            ]);

            wp_send_json(
                [
                    'redirect_url' => $transactionModel->getReceiptPageUrl(),
                    'order'        => [
                        'uuid' => $transactionModel->order->uuid,
                    ],
                    'message'      => __('Payment confirmed successfully. Redirecting...!', 'mercado-pago-for-fluent-cart')
                ], 200
            );
        }

        if ($paymentStatus === 'pending' || $paymentStatus === 'authorized') {
            wp_send_json([
                'status'  => 'pending',
                'redirect_url' => $transactionModel->getReceiptPageUrl(),
                'message' => __('Payment not approved/authorized yet', 'mercado-pago-for-fluent-cart')
            ], 200);
        }

        $this->confirmationFailed(400);
    }

    /**
     * Only a captured payment is paid: 'authorized' still waits for capture.
     */
    public function isPaidStatus($payment)
    {
        return Arr::get($payment, 'status') === 'approved';
    }

    /**
     * The payment must belong to this transaction: the guest nonce is shared by every
     * visitor, so a payment id from another order would otherwise mark this one paid.
     *
     * @return array|\WP_Error ['transaction' => OrderTransaction, 'payment' => array]
     */
    public function verifyConfirmation($paymentId, $transactionHash)
    {
        $paymentId = (string) $paymentId;

        if (!ctype_digit($paymentId) || empty($transactionHash)) {
            return new \WP_Error('invalid_request', __('Invalid payment confirmation request.', 'mercado-pago-for-fluent-cart'), ['status' => 400]);
        }

        $transactionModel = OrderTransaction::query()
            ->where('uuid', $transactionHash)
            ->where('payment_method', 'mercado_pago')
            ->first();

        if (!$transactionModel || ($transactionModel->vendor_charge_id && (string) $transactionModel->vendor_charge_id !== $paymentId)) {
            return new \WP_Error('not_found', __('Payment not found for this order.', 'mercado-pago-for-fluent-cart'), ['status' => 404]);
        }

        $usedByAnotherCharge = OrderTransaction::query()
            ->where('vendor_charge_id', $paymentId)
            ->where('payment_method', 'mercado_pago')
            ->where('transaction_type', Status::TRANSACTION_TYPE_CHARGE)
            ->where('id', '!=', $transactionModel->id)
            ->exists();

        if ($usedByAnotherCharge) {
            return new \WP_Error('not_found', __('Payment not found for this order.', 'mercado-pago-for-fluent-cart'), ['status' => 404]);
        }

        $payment = MercadoPagoAPI::getMercadoPagoObject('v1/payments/' . $paymentId);

        if (is_wp_error($payment)) {
            return new \WP_Error('remote_error', $payment->get_error_message(), ['status' => 400]);
        }

        if ((string) Arr::get($payment, 'external_reference') !== (string) $transactionModel->uuid) {
            return new \WP_Error('not_found', __('Payment not found for this order.', 'mercado-pago-for-fluent-cart'), ['status' => 404]);
        }

        return [
            'transaction' => $transactionModel,
            'payment'     => $payment,
        ];
    }

    public function confirmPaymentSuccessByCharge(OrderTransaction $transactionModel, $args = [])
    {
        $vendorChargeId = Arr::get($args, 'vendor_charge_id');
        $transactionData = Arr::get($args, 'charge');
        $subscriptionData = Arr::get($args, 'subscription_data', []);
        $billingInfo = Arr::get($args, 'billing_info', []);

        if ($transactionModel->status === Status::TRANSACTION_SUCCEEDED) {
            return;
        }

        $order = Order::query()->where('id', $transactionModel->order_id)->first();

        if (!$order) {
            return;
        }

        $amount = Helper::toCent(Arr::get($transactionData, 'transaction_amount', 0));
        $currency = strtoupper((string) Arr::get($transactionData, 'currency_id'));

        if ($currency && $currency !== strtoupper((string) $order->currency)) {
            fluent_cart_add_log(__('Mercado Pago Currency Mismatch', 'mercado-pago-for-fluent-cart'), sprintf(
                /* translators: 1: currency charged by Mercado Pago, 2: order currency, 3: Mercado Pago payment ID */
                __('Mercado Pago charged in %1$s but the order is in %2$s. Payment ID: %3$s', 'mercado-pago-for-fluent-cart'),
                $currency,
                $order->currency,
                $vendorChargeId
            ), 'warning', [
                'module_name' => 'order',
                'module_id'   => $order->id,
            ]);
        }

        $metaData = array_merge($transactionModel->meta ?? [], $billingInfo);

        // Mercado Pago's date_approved is when the payment was approved — a
        // payment can be created pending and approved later, so it beats the
        // model hook's fallback now() stamp, which for a delayed webhook would
        // be the (later) processing time, not the approval time.
        $approvedAt = Arr::get($transactionData, 'date_approved') ?: Arr::get($transactionData, 'date_created');
        if ($approvedAt && empty($metaData['settled_at'])) {
            $metaData['settled_at'] = DateTime::anyTimeToGmt($approvedAt)->format('Y-m-d H:i:s');
        }

        // Update transaction
        $transactionUpdateData = array_filter([
            'order_id'             => $order->id,
            'total'                => $amount,
            'status'               => Status::TRANSACTION_SUCCEEDED,
            'payment_method'       => 'mercado_pago',
            'card_last_4'          => Arr::get($billingInfo, 'last4', ''),
            'card_brand'           => Arr::get($billingInfo, 'brand', ''),
            'payment_method_type'  => Arr::get($billingInfo, 'payment_method_type', ''),
            'vendor_charge_id'     => $vendorChargeId,
            'meta'                 => $metaData
        ]);

        $transactionModel->fill($transactionUpdateData);
        $transactionModel->save();

        fluent_cart_add_log(__('Mercado Pago Payment Confirmation', 'mercado-pago-for-fluent-cart'), __('Payment confirmation received from Mercado Pago. Payment ID:', 'mercado-pago-for-fluent-cart') . ' ' . $vendorChargeId, 'info', [
            'module_name' => 'order',
            'module_id' => $order->id,
        ]);
        
        (new StatusHelper($order))->syncOrderStatuses($transactionModel);

        return $order;
    }

    public function confirmationFailed($code = 422)
    {
        wp_send_json([
            'status'  => 'failed',
            'message' => __('Payment confirmation failed', 'mercado-pago-for-fluent-cart')
        ], $code);
    }
}