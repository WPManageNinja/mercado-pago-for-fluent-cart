<?php

namespace Tests\Integration;

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\OrderTransaction;
use lucatume\WPBrowser\TestCase\WPTestCase;
use MercadoPagoFluentCart\MercadoPagoGateway;
use MercadoPagoFluentCart\MercadoPagoHelper;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;

class MercadoPagoAutoCancelTest extends WPTestCase
{
    private $searches = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->searches = 0;
        add_filter('pre_http_request', function () {
            $this->searches++;

            return [
                'response' => ['code' => 200, 'message' => 'OK'],
                'body'     => wp_json_encode(['results' => [], 'paging' => ['total' => 0]]),
                'headers'  => [],
                'cookies'  => [],
            ];
        });
    }

    protected function tearDown(): void
    {
        remove_all_filters('pre_http_request');
        parent::tearDown();
    }

    /**
     * @dataProvider liveOrders
     */
    public function test_a_mode_without_keys_is_skipped_only_when_it_was_not_used(?int $trackedDaysAgo, array $modes, string $testToken, bool $expected, int $searches): void
    {
        delete_option(MercadoPagoHelper::MODES_SINCE_OPTION);
        if ($trackedDaysAgo !== null) {
            update_option(MercadoPagoHelper::MODES_SINCE_OPTION, time() - $trackedDaysAgo * DAY_IN_SECONDS);
        }

        $transaction = $this->createTransaction(time() - 3 * DAY_IN_SECONDS);
        foreach ($modes as $mode) {
            MercadoPagoHelper::savePaymentMode($transaction, $mode);
        }

        $gateway = new MercadoPagoGateway();
        $gateway->settings->settings['live_access_token'] = Helper::encryptKey('APP_USR-live');
        $gateway->settings->settings['test_access_token'] = $testToken === '' ? '' : Helper::encryptKey($testToken);

        $this->assertSame($expected, $gateway->confirmAutoCancel(false, [
            'order'        => $transaction->order,
            'transactions' => [$transaction->fresh()],
        ]));
        $this->assertSame($searches, $this->searches);
    }

    public function liveOrders(): array
    {
        return [
            'nothing sent'                     => [4, [], '', true, 1],
            'sent in live only'                => [4, ['live'], '', true, 1],
            'sent in test, test keys removed'  => [4, ['live', 'test'], '', false, 0],
            'sent in test, test keys present'  => [4, ['live', 'test'], 'APP_USR-test', true, 2],
            'placed before the tracking'       => [1, [], '', false, 0],
            'tracking not started'             => [null, [], '', false, 0],
        ];
    }

    public function test_saving_a_mode_keeps_meta_written_after_the_row_was_loaded(): void
    {
        $transaction = $this->createTransaction(time());
        $loadedEarlier = $transaction->fresh();
        $transaction->update(['meta' => ['webhook' => 'yes']]);

        MercadoPagoHelper::savePaymentMode($loadedEarlier, 'live');
        MercadoPagoHelper::savePaymentMode($loadedEarlier, 'test');
        MercadoPagoHelper::savePaymentMode($loadedEarlier, 'live');

        $expected = ['webhook' => 'yes', MercadoPagoHelper::MODES_META_KEY => ['live', 'test']];
        $this->assertSame($expected, $transaction->fresh()->meta);
        $this->assertSame($expected, $loadedEarlier->meta);
    }

    private function createTransaction(int $createdAt): OrderTransaction
    {
        $order = (new OrderFactory())->create([
            'customer_id'    => (new CustomerFactory())->create()->id,
            'currency'       => 'BRL',
            'payment_method' => 'mercado_pago',
            'mode'           => 'live',
            'payment_status' => Status::PAYMENT_PENDING,
        ]);

        $transaction = OrderTransaction::query()->create([
            'order_id'         => $order->id,
            'transaction_type' => Status::TRANSACTION_TYPE_CHARGE,
            'payment_method'   => 'mercado_pago',
            'payment_mode'     => 'live',
            'status'           => Status::TRANSACTION_PENDING,
            'currency'         => 'BRL',
            'total'            => 10000,
            'uuid'             => md5(wp_generate_uuid4()),
        ]);
        OrderTransaction::query()->where('id', $transaction->id)->update(['created_at' => gmdate('Y-m-d H:i:s', $createdAt)]);

        return $transaction->fresh();
    }
}
