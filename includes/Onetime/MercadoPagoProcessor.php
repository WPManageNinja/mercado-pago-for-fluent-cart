<?php

namespace MercadoPagoFluentCart\Onetime;

use FluentCart\App\Services\Payments\PaymentInstance;
use MercadoPagoFluentCart\API\MercadoPagoAPI;
use MercadoPagoFluentCart\MercadoPagoHelper;
use MercadoPagoFluentCart\Settings\MercadoPagoSettingsBase;
use FluentCart\App\App;
use FluentCart\App\Helpers\AddressHelper;
use FluentCart\Framework\Support\Arr;

class MercadoPagoProcessor
{
    public function handleSinglePayment(PaymentInstance $paymentInstance, $paymentArgs = [])
    {
        $mpFormData = Arr::get(App::request()->all(), 'mp_form_data', '');
        $mpSelectedPaymentMethod = sanitize_text_field(Arr::get(App::request()->all(), 'mp_selected_payment_method', ''));


        $mpFormData = json_decode($mpFormData, true) ?? [];

        $paymentMethodId = Arr::get($mpFormData, 'payment_method_id', '');

        // if ($paymentMethodId === 'bolbradesco' && (new MercadoPagoSettingsBase())->get('boleto_payment_enabled') == 'no'){

        //     return [
        //         'status' => 'failed',
        //         'message' => __('Boleto payment is not enabled', 'mercado-pago-for-fluent-cart'),
        //         'data' => [
        //             'payment_data' => $mpFormData,
        //             'intent' => 'onetime'
        //         ]
        //     ];

        // }

        $ipAddress = AddressHelper::getIpAddress();

        if (is_wp_error($mpFormData)) {
            return $mpFormData;
        }

        $order = $paymentInstance->order;
        $transaction = $paymentInstance->transaction;
        $fcCustomer = $paymentInstance->order->customer;

        // Format amount based on currency
        $amount = MercadoPagoHelper::formatAmount($transaction->total, $transaction->currency);
        $payerInfo = MercadoPagoHelper::formatPayerInfo($fcCustomer, $order->billing_address, $mpFormData);

        $paymentData = [
            'transaction_amount' => $amount,
            'token' => Arr::get($mpFormData, 'token', ''),
            'description' => __('Fct Order #', 'mercado-pago-for-fluent-cart') . $order->uuid,
            'installments' => Arr::get($mpFormData, 'installments', 1),
            'payment_method_id' => Arr::get($mpFormData, 'payment_method_id', ''),
            'issuer_id' => Arr::get($mpFormData, 'issuer_id', ''),
            'payer' => $payerInfo,
            'external_reference' => $transaction->uuid,
            'metadata' => [
                'order_hash' => $order->uuid,
                'transaction_hash' => $transaction->uuid,
            ],
            'notification_url' => $this->getWebhookUrl(),
            'callback_url' => $transaction->getReceiptPageUrl(),
        ];

        if (Arr::get($payerInfo, 'address')) {
            $paymentData['payer']['address'] = Arr::get($payerInfo, 'address', []);
        }

        if ($paymentMethodId === 'pse') {
            $paymentData['transaction_details'] = [
                'financial_institution' => Arr::get($mpFormData, 'transaction_details.financial_institution', ''),
            ];
            $paymentData['payer']['entity_type'] = Arr::get($mpFormData, 'payer.entity_type', '');
            $paymentData['additional_info'] = ['ip_address' => $ipAddress];

            // PSE needs at least one of street, city or postcode. Send only the fields we have.
            $address = array_filter((array) Arr::get($paymentData, 'payer.address', []), function ($value) {
                return $value !== '' && $value !== null;
            });
            if (!empty($address['street_name']) && empty($address['street_number'])) {
                $address['street_number'] = preg_match('/\b\d+[A-Za-z]*\b/', $address['street_name'], $matches) ? $matches[0] : '00';
            }
            if (empty($address['federal_unit']) && $order->billing_address && $order->billing_address->state) {
                $address['federal_unit'] = (string) $order->billing_address->state;
            }
            if ($address) {
                $paymentData['payer']['address'] = $address;
            } else {
                unset($paymentData['payer']['address']);
            }

            // PSE wants a 3-digit area code. A 12-digit number starting with 57 carries Colombia's country code.
            $phone = $order->billing_address ? preg_replace('/\D/', '', (string) $order->billing_address->phone) : '';
            if (strlen($phone) === 12 && strpos($phone, '57') === 0) {
                $phone = substr($phone, 2);
            }
            if (strlen($phone) > 3) {
                $paymentData['payer']['phone'] = [
                    'area_code' => substr($phone, 0, 3),
                    'number'    => substr($phone, 3),
                ];
            }
        }


        $paymentData = apply_filters('fluent_cart/mercadopago/onetime_payment_args', $paymentData, [
            'order'       => $order,
            'transaction' => $transaction
        ]);

        $paymentData = array_filter($paymentData, function($value) {
            return !empty($value);
        });


        MercadoPagoHelper::savePaymentMode($transaction, (new MercadoPagoSettingsBase())->getMode());

        $result = MercadoPagoAPI::createMercadoPagoObject('v1/payments', $paymentData);

        

        if (is_wp_error($result)) {
            $message = $result->get_error_message();
            if ($paymentMethodId === 'bolbradesco' && Arr::get((array) $result->get_error_data(), 'status') === 400) {
                $message = __('Address is not valid. Please check your address and try again. For State, use the abbreviation of the state. E.g.: SP for São Paulo, RJ for Rio de Janeiro, etc.', 'mercado-pago-for-fluent-cart');
            }

            if ($paymentMethodId === 'pse') {
                $errorData = (array) $result->get_error_data();
                $logContent = sprintf(
                    /* translators: 1: HTTP status, 2: Mercado Pago error message, 3: Mercado Pago error response */
                    __('Mercado Pago rejected the PSE payment. Status: %1$s. Message: %2$s. Response: %3$s', 'mercado-pago-for-fluent-cart'),
                    Arr::get($errorData, 'status', ''),
                    $result->get_error_message(),
                    wp_json_encode(Arr::get($errorData, 'response') ?: [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                );

                // Mercado Pago answers 424 without naming the field when the phone or the address is missing.
                if (Arr::get($errorData, 'status') === 424) {
                    $sentAddress = (array) Arr::get($paymentData, 'payer.address', []);
                    $missing = '';
                    if (!Arr::get($paymentData, 'payer.phone')) {
                        $message = __('PSE needs a phone number in your billing address. Add one and try again, or choose another payment method.', 'mercado-pago-for-fluent-cart');
                        $missing = __('No billing phone was sent. PSE needs one. Turn on the Phone field in checkout billing fields.', 'mercado-pago-for-fluent-cart');
                    } elseif (!Arr::get($sentAddress, 'street_name') && !Arr::get($sentAddress, 'zip_code') && !Arr::get($sentAddress, 'city') && !Arr::get($sentAddress, 'street_number')) {
                        $message = __('PSE needs a billing address with a street, city or postcode. Add one and try again, or choose another payment method.', 'mercado-pago-for-fluent-cart');
                        $missing = __('No billing street, city or postcode was sent. PSE needs at least one.', 'mercado-pago-for-fluent-cart');
                    }
                    if ($missing) {
                        $logContent .= ' ' . $missing;
                    }
                }

                fluent_cart_add_log(__('Mercado Pago PSE Payment Failed', 'mercado-pago-for-fluent-cart'), $logContent, 'error', [
                    'module_name' => 'order',
                    'module_id'   => $order->id,
                    'log_type'    => 'payment',
                ]);
            }

            return [
                'status' => 'failed',
                'message' => $message,
                'data' => [
                    'payment_data' => $paymentData,
                    'intent' => 'onetime',
                    'transaction_hash' => $transaction->uuid,
                    'amount' => $amount,
                    'currency' => $transaction->currency,
                ]
            ];
        }


        if (!in_array(Arr::get($result, 'status'), ['approved', 'authorized', 'pending', 'in_process'])) {
            if ($paymentMethodId === 'pse') {
                fluent_cart_add_log(__('Mercado Pago PSE Payment Failed', 'mercado-pago-for-fluent-cart'), sprintf(
                    /* translators: 1: Mercado Pago payment status, 2: Mercado Pago status detail */
                    __('Mercado Pago did not accept the PSE payment. Status: %1$s. Detail: %2$s', 'mercado-pago-for-fluent-cart'),
                    Arr::get($result, 'status', ''),
                    Arr::get($result, 'status_detail', '')
                ), 'error', [
                    'module_name' => 'order',
                    'module_id'   => $order->id,
                    'log_type'    => 'payment',
                ]);
            }

            return [
                'status' => 'failed',
                'message' => __('Payment failed', 'mercado-pago-for-fluent-cart'),
                'data' => [
                    'payment_data' => $paymentData,
                    'intent' => 'onetime',
                    'transaction_hash' => $transaction->uuid,
                    'amount' => $amount,
                    'currency' => $transaction->currency,
                ]
            ];
        }

        // update transaction status  + vendor charge id
        $transaction->update([
            'vendor_charge_id' => Arr::get($result, 'id', ''),
        ]);


        return [
            'status'       => 'success',
            'nextAction'   => 'mercado_pago',
            'actionName'   => 'custom',
            'message'      => __('Please complete your payment', 'mercado-pago-for-fluent-cart'),
            'data'         => [
                'payment' => $result,
                'order_data' => [
                    'order_hash' => $order->uuid,
                    'transaction_hash' => $transaction->uuid,
                ],
                'mode' => 'onetime',
                'receipt_page_url' => $transaction->getReceiptPageUrl(),
                'redirect_url' => Arr::get($result, 'transaction_details.external_resource_url', ''), // we might remove this later
            ]
        ];
    }

    public function getWebhookUrl()
    {
        return site_url('?fluent-cart=fct_payment_listener_ipn&method=mercado_pago&source_news=webhooks');
    }
}

