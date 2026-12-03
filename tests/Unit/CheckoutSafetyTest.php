<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\CartController;
use App\Http\Controllers\Api\OrderController;
use App\Models\AppUser;
use App\Models\CartItem;
use App\Models\Coupon;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\Order;
use App\Services\CartPricingService;
use App\Services\CustomerIdentity;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Routing\ResponseFactory as ResponseFactoryContract;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\ResponseFactory;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\TranslationServiceProvider;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\ValidationServiceProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpKernel\Exception\HttpException;

class CheckoutSafetyTest extends TestCase
{
    private Application $app;
    private Capsule $db;
    private string $originalTimezone;

    protected function setUp(): void
    {
        $this->originalTimezone = date_default_timezone_get();
        date_default_timezone_set('Asia/Kolkata');
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::create(2026, 12, 2, 12, 0, 0, 'Asia/Kolkata'));
        $this->app = new Application(dirname(__DIR__, 2));
        $this->app->instance('config', new Repository(['app' => ['key' => 'test'], 'database' => [], 'translation' => ['loader' => 'file']]));
        $this->app->instance('path.lang', dirname(__DIR__, 2) . '/resources/lang');
        $this->app->instance('log', new NullLogger);
        $this->app->instance('files', new \Illuminate\Filesystem\Filesystem);
        $this->app->instance(ResponseFactoryContract::class, new ResponseFactory(
            $this->createMock(ViewFactory::class), $this->createMock(Redirector::class)
        ));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        $this->db = new Capsule($this->app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->db->setEventDispatcher($this->app['events']);
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
        \Illuminate\Database\Eloquent\Model::clearBootedModels();
        $this->app->instance('db', $this->db->getDatabaseManager());
        $this->app->register(TranslationServiceProvider::class);
        $this->app->register(ValidationServiceProvider::class);
        $schema = $this->db->schema();
        $schema->create('app_users', function (Blueprint $t) { $t->id(); $t->timestamps(); });
        $schema->create('app_owner_shops', function (Blueprint $t) { $t->id('shop_id'); $t->string('status')->default('active'); $t->decimal('latitude')->default(20); $t->decimal('longitude')->default(78); });
        $schema->create('shop_schedules', function (Blueprint $t) { $t->id(); $t->integer('shop_id'); $t->integer('day_of_week'); $t->time('open_time')->nullable(); $t->time('close_time')->nullable(); $t->boolean('is_closed')->default(false); });
        $schema->create('user_addresses', function (Blueprint $t) { $t->id(); $t->integer('user_id'); foreach (['label', 'address_line', 'city', 'state', 'pincode'] as $c) $t->string($c)->nullable(); $t->decimal('lat')->default(20); $t->decimal('lng')->default(78); });
        $schema->create('items', function (Blueprint $t) {
            $t->id(); $t->integer('shop_id')->default(1); $t->string('item_name')->default('Cake'); $t->string('slug')->nullable(); $t->string('status')->default('active');
            $t->string('item_type')->default('single');
            foreach (['price' => 100, 'gst_percent' => 5, 'cess_percent' => 0] as $c => $v) $t->decimal($c)->default($v);
            $t->decimal('offer_price')->nullable(); $t->integer('min_quantity')->default(1); $t->integer('max_quantity')->nullable(); $t->boolean('is_tax_inclusive')->default(false);
            $t->integer('stock_quantity')->default(10); $t->boolean('track_inventory')->default(true); $t->timestamps(); $t->softDeletes();
        });
        $schema->create('item_combo_components', function (Blueprint $t) { $t->id(); $t->integer('combo_id'); $t->integer('item_id'); $t->integer('variant_id')->nullable(); $t->integer('quantity')->default(1); $t->timestamps(); });
        $schema->create('item_variants', function (Blueprint $t) { $t->id(); $t->integer('item_id'); $t->string('label')->default('Small'); $t->decimal('price')->default(50); $t->decimal('offer_price')->nullable(); $t->decimal('gst_percent')->default(5); $t->integer('min_quantity')->default(1); $t->boolean('is_default')->default(true); $t->string('status')->default('active'); $t->timestamps(); });
        $schema->create('cart_items', function (Blueprint $t) { $t->id(); foreach (['user_id', 'owner_id', 'item_id', 'quantity'] as $c) $t->integer($c); $t->integer('variant_id')->nullable(); foreach (['price', 'offer_price'] as $c) $t->decimal($c)->nullable(); foreach (['item_name', 'variant_label'] as $c) $t->string($c)->nullable(); $t->timestamps(); });
        $schema->create('orders', function (Blueprint $t) {
            $t->id(); $t->integer('user_id'); $t->integer('shop_id');
            foreach (['total_amount', 'gst_amount', 'tax_amount', 'delivery_charge', 'handling_fee', 'packing_fee', 'discount_amount', 'wallet_used', 'final_amount'] as $c) $t->decimal($c)->default(0);
            foreach (['coupon_id', 'cancel_reason_id'] as $c) $t->integer($c)->nullable();
            foreach (['coupon_code', 'payment_method', 'payment_status', 'payment_reference', 'status', 'special_instructions', 'address_label', 'address_line', 'city', 'state', 'pincode', 'expected_delivery_at', 'idempotency_key', 'checkout_fingerprint', 'cancel_remark'] as $c) $t->string($c)->nullable();
            $t->decimal('lat')->nullable(); $t->decimal('lng')->nullable(); $t->timestamps(); $t->unique(['user_id', 'idempotency_key']);
        });
        $schema->create('order_items', function (Blueprint $t) { $t->id(); foreach (['order_id', 'item_id', 'quantity'] as $c) $t->integer($c); $t->integer('variant_id')->nullable(); foreach (['price', 'offer_price', 'item_total', 'gst_amount'] as $c) $t->decimal($c); $t->text('item'); });
        $schema->create('app_settings', function (Blueprint $t) { $t->id(); $t->string('key'); $t->string('value'); });
        $schema->create('delivery_charges', function (Blueprint $t) { $t->id(); foreach (['min_distance', 'max_distance', 'charge_amount', 'free_above_amount'] as $c) $t->decimal($c)->nullable(); $t->integer('priority')->default(0); $t->boolean('status')->default(true); });
        $schema->create('platform_fees', function (Blueprint $t) { $t->id(); foreach (['handling_fee', 'packing_fee', 'min_order_amount', 'max_order_amount'] as $c) $t->decimal($c)->nullable(); $t->integer('priority')->default(0); $t->boolean('status')->default(true); });
        $schema->create('delivery_timeline', function (Blueprint $t) { $t->id(); $t->integer('order_id'); $t->string('status'); $t->string('message'); $t->timestamp('created_at'); });
        $schema->create('delivery_assignments', function (Blueprint $t) { $t->id(); $t->integer('order_id'); $t->integer('delivery_boy_id')->nullable(); $t->string('status'); $t->timestamps(); });
        $schema->create('delivery_boys', function (Blueprint $t) { $t->id(); $t->integer('current_active_orders')->default(0); $t->timestamps(); });
        $schema->create('wallets', function (Blueprint $t) { $t->id(); $t->integer('user_id'); $t->decimal('balance')->default(0); $t->timestamps(); });
        $schema->create('wallet_transactions', function (Blueprint $t) { $t->id(); $t->integer('wallet_id')->nullable(); $t->integer('user_id'); $t->integer('reference_id')->nullable(); foreach (['amount', 'balance_after'] as $c) $t->decimal($c); foreach (['type', 'note', 'description', 'reference_type'] as $c) $t->string($c)->nullable(); $t->timestamp('created_at')->useCurrent(); });
        $schema->create('cancel_reasons', function (Blueprint $t) { $t->id(); $t->string('reason'); });
        $schema->create('coupons', function (Blueprint $t) {
            $t->id(); $t->string('code'); $t->string('title')->default('Coupon'); $t->string('discount_type')->default('percent');
            foreach (['discount_value', 'min_order_amount', 'used_count'] as $c) $t->decimal($c)->default(0);
            foreach (['max_discount_amount', 'usage_limit'] as $c) $t->decimal($c)->nullable();
            $t->integer('usage_per_user')->default(1); $t->string('applicable_to')->default('all'); $t->text('applicable_ids')->nullable();
            $t->dateTime('valid_from'); $t->dateTime('valid_until'); $t->boolean('is_active')->default(true); $t->timestamps();
        });
        $schema->create('coupon_usages', function (Blueprint $t) { $t->id(); foreach (['coupon_id', 'user_id', 'order_id'] as $c) $t->integer($c); $t->decimal('discount_given'); $t->timestamp('used_at')->useCurrent(); });
        AppUser::create(['id' => 1]);
        $this->db->table('app_owner_shops')->insert(['shop_id' => 1]);
        $this->db->table('shop_schedules')->insert(['shop_id' => 1, 'day_of_week' => now()->dayOfWeek, 'open_time' => '09:00:00', 'close_time' => '21:00:00']);
        $this->db->table('user_addresses')->insert(['id' => 1, 'user_id' => 1]);
        $this->db->table('cancel_reasons')->insert(['id' => 1, 'reason' => 'Changed mind']);
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Carbon::setTestNow();
        date_default_timezone_set($this->originalTimezone);
        parent::tearDown();
    }

    private function request(array $data = []): Request
    {
        $request = Request::create('/', 'POST', $data);
        $request->setUserResolver(fn () => AppUser::find(1));
        $this->app->instance('request', $request);
        return $request;
    }

    private function cart(array $attributes = []): Item
    {
        $item = Item::create($attributes);
        CartItem::create(['user_id' => 1, 'owner_id' => 1, 'item_id' => $item->id, 'quantity' => 2, 'price' => 1]);
        return $item;
    }

    private function checkout(array $data = []): \Illuminate\Http\JsonResponse
    {
        return (new OrderController)->createOrder($this->request(array_merge([
            'shop_id' => 1, 'address_id' => 1, 'payment_method' => 'cod',
        ], $data)));
    }

    public function testCheckoutUsesCatalogPricesPersistsTaxAndReservesStock(): void
    {
        $item = $this->cart();
        $response = $this->checkout();
        $this->assertSame(201, $response->getStatusCode(), $response->getContent());
        $order = Order::first();
        $this->assertEquals(200, $order->total_amount);
        $this->assertEquals(10, $order->gst_amount);
        $this->assertEquals(10, $order->tax_amount);
        $this->assertEquals(210, $order->final_amount);
        $this->assertEquals(8, $item->fresh()->stock_quantity);
        $this->assertSame(0, CartItem::count());
    }

    public function testIdempotencyReplaysWithoutConsumingNewCartAndRejectsChangedCheckout(): void
    {
        $item = $this->cart();
        $key = ['idempotency_key' => 'test-checkout-123456'];
        $this->assertSame(201, $this->checkout($key)->getStatusCode());
        $this->cart();
        $this->assertSame(200, $this->checkout($key)->getStatusCode());
        $this->assertSame(409, $this->checkout($key + ['special_instructions' => 'Changed'])->getStatusCode());
        $this->assertSame(1, Order::count());
        $this->assertSame(1, CartItem::count());
        $this->assertEquals(8, $item->fresh()->stock_quantity);
    }

    public function testInvalidVariantNeverFallsBackToBasePrice(): void
    {
        $item = $this->cart();
        $other = Item::create([]);
        $variant = ItemVariant::create(['item_id' => $other->id]);
        CartItem::query()->update(['variant_id' => $variant->id]);
        $this->assertSame(422, $this->checkout()->getStatusCode());
        $this->assertSame(0, Order::count());
        $this->assertEquals(10, $item->fresh()->stock_quantity);
    }

    public function testInsufficientStockAndWalletRollbackEverything(): void
    {
        $item = $this->cart(['stock_quantity' => 1]);
        $this->assertSame(422, $this->checkout()->getStatusCode());
        $item->update(['stock_quantity' => 10]);
        $this->assertSame(422, $this->checkout(['payment_method' => 'wallet'])->getStatusCode());
        $this->assertEquals(10, $item->fresh()->stock_quantity);
        $this->assertSame(0, Order::count());
        $this->assertSame(1, CartItem::count());
    }

    public function testWalletPaymentAndRepeatedCancellationRefundOnlyOnce(): void
    {
        $item = $this->cart();
        AppUser::find(1)->getOrCreateWallet()->update(['balance' => 300]);
        $this->assertSame(201, $this->checkout(['payment_method' => 'wallet'])->getStatusCode());
        $order = Order::first();
        $this->assertSame('paid', $order->payment_status);
        $this->assertEquals(90, AppUser::find(1)->wallet->balance);
        for ($i = 0; $i < 2; $i++) {
            $response = (new OrderController)->cancelOrder($this->request(['cancel_reason_id' => 1]), $order->id);
            $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        }
        $this->assertEquals(300, AppUser::find(1)->wallet->balance);
        $this->assertEquals(10, $item->fresh()->stock_quantity);
        $this->assertSame(2, $this->db->table('wallet_transactions')->count());
    }

    public function testIdentityRejectsAnotherCustomersIdBeforeValidation(): void
    {
        $this->expectException(HttpException::class);
        $this->expectExceptionCode(0);
        CustomerIdentity::enforce($this->request(['user_id' => 2]));
    }

    public function testCartRejectsForeignVariantAndCumulativeQuantityAboveLimit(): void
    {
        $item = $this->cart();
        $foreign = ItemVariant::create(['item_id' => 999]);
        try {
            (new CartController)->addToCart($this->request(['owner_id' => 1, 'item_id' => $item->id, 'variant_id' => $foreign->id, 'quantity' => 1]));
            $this->fail('Foreign variant accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('variant_id', $e->errors());
        }
        $this->expectException(ValidationException::class);
        (new CartController)->addToCart($this->request(['owner_id' => 1, 'item_id' => $item->id, 'quantity' => 50]));
    }

    public function testInclusiveTaxAndZeroOfferPriceAreNotChargedTwice(): void
    {
        $pricing = new CartPricingService;
        $item = new Item(['price' => 105, 'gst_percent' => 5, 'is_tax_inclusive' => true, 'status' => 'active']);
        $line = $pricing->line($item, null, 1);
        $this->assertEquals(100, $line['line_total']);
        $this->assertEquals(5, $line['gst_amount']);
        $item->offer_price = 0;
        $this->assertEquals(0, $pricing->line($item, null, 1)['line_total']);
    }

    public function testCouponCannotDiscountBeyondSubtotalAndHonorsScope(): void
    {
        $coupon = new Coupon(['discount_type' => 'percent', 'discount_value' => 200, 'applicable_to' => 'shop', 'applicable_ids' => [2]]);
        $this->assertEquals(100, $coupon->calculateDiscount(100));
        $this->assertFalse($coupon->appliesTo(new Item(['shop_id' => 1])));
        $this->assertTrue($coupon->appliesTo(new Item(['shop_id' => 2])));
    }

    private function coupon(array $attributes = []): Coupon
    {
        return Coupon::create(array_merge(['code' => 'SAVE', 'discount_value' => 10,
            'valid_from' => now()->subDay(), 'valid_until' => now()->addDay()], $attributes));
    }

    public function testCouponScopeMinimumUsageAndDiscountedTaxAreAuthoritative(): void
    {
        $item = $this->cart();
        $coupon = $this->coupon(['applicable_to' => 'shop', 'applicable_ids' => [2]]);
        $this->assertSame(422, $this->checkout(['coupon_code' => 'SAVE'])->getStatusCode());
        $coupon->update(['applicable_to' => 'all', 'min_order_amount' => 250]);
        $this->assertSame(422, $this->checkout(['coupon_code' => 'SAVE'])->getStatusCode());
        $coupon->update(['min_order_amount' => 0]);
        $response = $this->checkout(['coupon_code' => 'SAVE']);
        $this->assertSame(201, $response->getStatusCode(), $response->getContent());
        $order = Order::first();
        $this->assertEquals(20, $order->discount_amount);
        $this->assertEquals(9, $order->gst_amount);
        $this->assertEquals(189, $order->final_amount);
        $this->assertEquals(1, $coupon->fresh()->used_count);
        $this->cart();
        $this->assertSame(422, $this->checkout(['coupon_code' => 'SAVE'])->getStatusCode());
        $this->assertEquals(8, $item->fresh()->stock_quantity);
        $this->assertSame(1, Order::count());
    }

    public function testFeeUpperBoundAndOpenEndedDeliveryRuleApplyToCartAndCheckout(): void
    {
        $this->cart();
        $this->db->table('platform_fees')->insert([
            ['handling_fee' => 99, 'packing_fee' => 99, 'max_order_amount' => 100, 'priority' => 100],
            ['handling_fee' => 4, 'packing_fee' => 6, 'max_order_amount' => null, 'priority' => 0],
        ]);
        $this->db->table('delivery_charges')->insert(['min_distance' => 0, 'max_distance' => null, 'charge_amount' => 17, 'free_above_amount' => 500]);
        $this->request(['address_id' => 1]);
        $quote = (new CartController)->listCart(1)->getData(true)['data'];
        $this->assertEquals(17, $quote['delivery_charge']);
        $this->assertEquals(4, $quote['handling_fee']);
        $this->assertEquals(6, $quote['packing_fee']);
        $this->assertFalse($quote['delivery_is_estimate']);
        $response = $this->checkout();
        $this->assertSame(201, $response->getStatusCode(), $response->getContent());
        $this->assertEquals($quote['total_with_gst'], Order::first()->final_amount);
        $this->assertEquals(237, Order::first()->final_amount);
    }

    public function testCartCouponPreviewIgnoresCallerAmount(): void
    {
        $this->cart();
        $this->coupon();
        $response = (new CartController)->applyCoupon($this->request(['coupon_code' => 'SAVE', 'order_amount' => 99999]));
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertEquals(20, $response->getData(true)['discount']);
    }

    public function testCancellationThroughOtherEloquentEntryPointsReleasesStockOnce(): void
    {
        $item = $this->cart();
        $this->assertSame(201, $this->checkout()->getStatusCode());
        $order = Order::first();
        $order->update(['status' => 'cancelled']);
        \App\Services\OrderInventory::release($order->id);
        $this->assertEquals(10, $item->fresh()->stock_quantity);
        $this->assertFalse($order->items()->first()->item['inventory_reserved']);
    }

    public function testRefundLedgerIdentityPreventsDuplicateCreditsAcrossEntryPoints(): void
    {
        $wallet = AppUser::find(1)->getOrCreateWallet();
        $wallet->credit(10, 'First refund', 'order_refund', 7);
        $wallet->credit(10, 'Retry refund', 'order_refund', 7);
        $this->assertEquals(10, $wallet->fresh()->balance);
        $this->assertSame(1, $this->db->table('wallet_transactions')->count());
        $this->expectException(\RuntimeException::class);
        $wallet->debit(11);
    }

    public function testDiscountAllocationNeverExceedsLineValueAndReconcilesCents(): void
    {
        $amounts = array_fill(0, 100, 0.01);
        $shares = (new CartPricingService)->discountShares($amounts, 0.73);
        $this->assertEqualsWithDelta(0.73, array_sum($shares), 0.000001);
        foreach ($shares as $share) {
            $this->assertGreaterThanOrEqual(0, $share);
            $this->assertLessThanOrEqual(0.01, $share);
        }
    }

    public function testCheckoutRejectsOtherShopCartAndAnotherCustomersAddress(): void
    {
        $this->cart();
        CartItem::create(['user_id' => 1, 'owner_id' => 2, 'item_id' => 1, 'quantity' => 1]);
        $this->assertSame(422, $this->checkout()->getStatusCode());
        CartItem::where('owner_id', 2)->delete();
        $this->db->table('user_addresses')->insert(['id' => 2, 'user_id' => 99]);
        $this->assertSame(422, $this->checkout(['address_id' => 2])->getStatusCode());
        $this->assertSame(0, Order::count());
    }

    public function testQuoteHasNoSideEffectsAndCreateMatchesItsAmount(): void
    {
        $item = $this->cart();
        $coupon = $this->coupon();
        $wallet = AppUser::find(1)->getOrCreateWallet();
        $wallet->update(['balance' => 50]);
        $input = ['address_id' => 1, 'payment_method' => 'cod', 'coupon_code' => 'SAVE', 'use_wallet' => true];
        $response = (new OrderController)->quoteOrder($this->request($input));
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $quote = $response->getData(true)['data'];
        $this->assertEquals(139, $quote['final_amount']);
        $this->assertEquals(50, $quote['wallet_used']);
        $this->assertEquals(9, $quote['gst_amount']);
        $this->assertEquals(10, $item->fresh()->stock_quantity);
        $this->assertEquals(50, $wallet->fresh()->balance);
        $this->assertEquals(0, $coupon->fresh()->used_count);
        $this->assertSame(0, $this->db->table('wallet_transactions')->count());
        $this->assertSame(0, $this->db->table('coupon_usages')->count());
        $this->assertSame(0, $this->db->table('delivery_timeline')->count());
        $this->assertSame(0, Order::count());
        $this->assertSame(1, CartItem::count());
        $response = (new OrderController)->createOrder($this->request($input + ['expected_amount' => $quote['final_amount'], 'quote_token' => $quote['quote_token']]));
        $this->assertSame(201, $response->getStatusCode(), $response->getContent());
        $order = Order::first();
        foreach ($quote as $key => $value) {
            if ($key === 'quote_token') continue;
            $this->assertEquals($value, $key === 'subtotal' ? $order->total_amount : $order->$key);
        }
    }

    public function testStaleExpectedAmountReturns409BeforeAnyMutation(): void
    {
        $item = $this->cart();
        $this->coupon();
        $wallet = AppUser::find(1)->getOrCreateWallet();
        $wallet->update(['balance' => 20]);
        $response = $this->checkout(['expected_amount' => 1, 'coupon_code' => 'SAVE', 'use_wallet' => true]);
        $this->assertSame(409, $response->getStatusCode(), $response->getContent());
        $this->assertSame('ORDER_TOTAL_CHANGED', $response->getData(true)['code']);
        $this->assertEquals(169, $response->getData(true)['data']['final_amount']);
        $this->assertEquals(10, $item->fresh()->stock_quantity);
        $this->assertEquals(20, $wallet->fresh()->balance);
        $this->assertSame(1, CartItem::count());
        $this->assertSame(0, Order::count());
        $this->assertSame(0, $this->db->table('coupon_usages')->count());
        $this->assertSame(0, $this->db->table('wallet_transactions')->count());
    }

    public function testQuoteDoesNotCreateWalletAndSharesServiceabilityAndStockValidation(): void
    {
        $item = $this->cart();
        $input = ['address_id' => 1, 'payment_method' => 'cod', 'use_wallet' => true];
        $this->assertSame(200, (new OrderController)->quoteOrder($this->request($input))->getStatusCode());
        $this->assertSame(0, $this->db->table('wallets')->count());
        $item->update(['stock_quantity' => 1]);
        $this->assertSame(422, (new OrderController)->quoteOrder($this->request($input))->getStatusCode());
        $item->update(['stock_quantity' => 10]);
        $this->db->table('user_addresses')->where('id', 1)->update(['lat' => 30]);
        $quote = (new OrderController)->quoteOrder($this->request($input));
        $create = $this->checkout($input);
        $this->assertSame(422, $quote->getStatusCode());
        $this->assertSame($quote->getData(true), $create->getData(true));
        $this->assertSame(0, Order::count());
    }

    public function testIdempotencyReplayWithoutShopIdWorksAfterCartWasCleared(): void
    {
        $this->cart();
        $input = ['address_id' => 1, 'payment_method' => 'cod', 'idempotency_key' => 'shop-inferred-key-12345'];
        $response = (new OrderController)->createOrder($this->request($input));
        $this->assertSame(201, $response->getStatusCode(), $response->getContent());
        $response = (new OrderController)->createOrder($this->request($input));
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertSame(1, Order::count());
    }

    private function quoteAndCreate(array $input = []): array
    {
        $input = array_merge(['address_id' => 1, 'payment_method' => 'cod'], $input);
        return [
            (new OrderController)->quoteOrder($this->request($input)),
            (new OrderController)->createOrder($this->request($input)),
        ];
    }

    public function testOnlineQuoteAndCreateFailClosedWithoutSideEffects(): void
    {
        $item = $this->cart();
        $coupon = $this->coupon();
        $wallet = AppUser::find(1)->getOrCreateWallet();
        $wallet->update(['balance' => 300]);
        foreach ($this->quoteAndCreate(['payment_method' => 'online', 'coupon_code' => 'SAVE', 'use_wallet' => true]) as $response) {
            $this->assertSame(422, $response->getStatusCode(), $response->getContent());
            $this->assertSame('UNSUPPORTED_PAYMENT_METHOD', $response->getData(true)['code']);
        }
        $this->assertEquals(10, $item->fresh()->stock_quantity);
        $this->assertEquals(300, $wallet->fresh()->balance);
        $this->assertEquals(0, $coupon->fresh()->used_count);
        $this->assertSame(0, Order::count());
        $this->assertSame(1, CartItem::count());
        $this->assertSame(0, $this->db->table('wallet_transactions')->count());
    }

    public function testQuoteAndCreateRespectMenuStatusAndScheduleSemantics(): void
    {
        $item = $this->cart();
        $shop = \App\Models\AppOwnerUser::find(1);
        $this->assertTrue($shop->isOpenNow());
        foreach (['inactive', 'pending', 'blocked'] as $status) {
            $this->db->table('app_owner_shops')->where('shop_id', 1)->update(['status' => $status]);
            foreach ($this->quoteAndCreate() as $response) {
                $this->assertSame(422, $response->getStatusCode());
                $this->assertArrayHasKey('shop_id', $response->getData(true)['errors']);
            }
        }
        $this->db->table('app_owner_shops')->where('shop_id', 1)->update(['status' => 'active']);
        foreach ([['is_closed' => true], ['is_closed' => false, 'open_time' => '13:00:00'], ['open_time' => '09:00:00', 'close_time' => '11:00:00']] as $change) {
            $this->db->table('shop_schedules')->update($change);
            $this->assertFalse($shop->isOpenNow());
            foreach ($this->quoteAndCreate() as $response) {
                $this->assertSame(422, $response->getStatusCode());
                $this->assertArrayHasKey('shop_id', $response->getData(true)['errors']);
            }
        }
        $this->db->table('shop_schedules')->delete();
        $this->assertFalse($shop->isOpenNow());
        foreach ($this->quoteAndCreate() as $response) {
            $this->assertSame(422, $response->getStatusCode());
        }
        $this->assertSame(0, Order::count());
        $this->assertSame(1, CartItem::count());
        $this->assertEquals(10, $item->fresh()->stock_quantity);
    }

    public function testConfiguredTimezoneAndInclusiveScheduleBoundaryMatchMenu(): void
    {
        // Noon IST is 06:30 UTC; use the existing application's now()/isOpenNow() semantics.
        $this->cart();
        $this->db->table('shop_schedules')->update(['open_time' => '12:00:00', 'close_time' => '12:00:00']);
        $this->assertTrue(\App\Models\AppOwnerUser::find(1)->isOpenNow());
        [$quote, $create] = $this->quoteAndCreate();
        $this->assertSame(200, $quote->getStatusCode(), $quote->getContent());
        $this->assertSame(201, $create->getStatusCode(), $create->getContent());
    }

    public function testComponentDefinedCombosWithTrackedStockFailClosed(): void
    {
        $combo = $this->cart(['item_type' => 'combo', 'track_inventory' => false]);
        $component = Item::create(['track_inventory' => true]);
        $this->db->table('item_combo_components')->insert(['combo_id' => $combo->id, 'item_id' => $component->id, 'quantity' => 2]);
        foreach ($this->quoteAndCreate() as $response) {
            $this->assertSame(422, $response->getStatusCode(), $response->getContent());
            $this->assertStringContainsString('component inventory reservations', $response->getData(true)['errors']['item_id'][0]);
        }
        $combo->update(['track_inventory' => true]);
        $component->update(['track_inventory' => false]);
        foreach ($this->quoteAndCreate() as $response) {
            $this->assertSame(422, $response->getStatusCode());
        }
        $this->assertEquals(10, $combo->fresh()->stock_quantity);
        $this->assertEquals(10, $component->fresh()->stock_quantity);
        $this->assertSame(0, Order::count());
        $this->assertSame(1, CartItem::count());
    }

    public function testUntrackedSimpleComboRemainsOrderableAndTrackedStandaloneComboUsesOwnStock(): void
    {
        $combo = $this->cart(['item_type' => 'combo', 'track_inventory' => false]);
        $component = Item::create(['track_inventory' => false]);
        $this->db->table('item_combo_components')->insert(['combo_id' => $combo->id, 'item_id' => $component->id]);
        [$quote, $create] = $this->quoteAndCreate();
        $this->assertSame(200, $quote->getStatusCode(), $quote->getContent());
        $this->assertSame(201, $create->getStatusCode(), $create->getContent());
        $this->assertEquals(10, $component->fresh()->stock_quantity);
        $standalone = $this->cart(['item_type' => 'combo', 'track_inventory' => true]);
        $this->assertSame(201, $this->checkout()->getStatusCode());
        $this->assertEquals(8, $standalone->fresh()->stock_quantity);
    }

    public function testMissingAndNestedComboComponentsFailClosed(): void
    {
        $combo = $this->cart(['item_type' => 'combo', 'track_inventory' => false]);
        $component = Item::create(['item_type' => 'combo', 'track_inventory' => false]);
        $this->db->table('item_combo_components')->insert(['combo_id' => $combo->id, 'item_id' => $component->id]);
        foreach ($this->quoteAndCreate() as $response) {
            $this->assertSame(422, $response->getStatusCode());
        }
        $component->delete();
        foreach ($this->quoteAndCreate() as $response) {
            $this->assertSame(422, $response->getStatusCode());
        }
        $this->assertSame(0, Order::count());
        $this->assertSame(1, CartItem::count());
    }

    public function testSummaryIncludesWalletUsedForReconciliation(): void
    {
        $this->cart();
        AppUser::find(1)->getOrCreateWallet()->update(['balance' => 50]);
        $this->assertSame(201, $this->checkout(['use_wallet' => true])->getStatusCode());
        $order = Order::first();
        $order->setRelation('owner', null);
        $summary = (new \ReflectionMethod(OrderController::class, 'formatOrderSummary'))->invoke(new OrderController, $order);
        $this->assertEquals(50, $summary['wallet_used']);
        $this->assertEquals(210, $summary['final_amount'] + $summary['wallet_used']);
    }

    private function currentQuote(array $input = []): array
    {
        $response = (new OrderController)->quoteOrder($this->request(array_merge(['address_id' => 1, 'payment_method' => 'cod'], $input)));
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $quote = $response->getData(true)['data'];
        $this->assertMatchesRegularExpression('/^v1\.[a-f0-9]{64}$/', $quote['quote_token']);
        return $quote;
    }

    public function testQuoteTokenRejectsSameTotalDifferentItemCartBeforeWrites(): void
    {
        $original = $this->cart();
        $quote = $this->currentQuote();
        $replacement = Item::create(['item_name' => 'Different cake']);
        CartItem::query()->update(['item_id' => $replacement->id]);
        $current = $this->currentQuote();
        $this->assertEquals($quote['final_amount'], $current['final_amount']);
        $this->assertNotSame($quote['quote_token'], $current['quote_token']);
        $response = $this->checkout(['expected_amount' => $quote['final_amount'], 'quote_token' => $quote['quote_token']]);
        $this->assertSame(409, $response->getStatusCode(), $response->getContent());
        $this->assertSame('CHECKOUT_CHANGED', $response->getData(true)['code']);
        $this->assertSame($current['quote_token'], $response->getData(true)['data']['quote_token']);
        $this->assertSame(0, Order::count());
        $this->assertSame(1, CartItem::count());
        $this->assertEquals(10, $original->fresh()->stock_quantity);
        $this->assertEquals(10, $replacement->fresh()->stock_quantity);
    }

    public function testQuoteTokenRejectsChangedAddressContentsWithSameIdAndTotal(): void
    {
        $item = $this->cart();
        $quote = $this->currentQuote();
        $this->db->table('user_addresses')->where('id', 1)->update(['address_line' => 'Different flat']);
        $current = $this->currentQuote();
        $this->assertEquals($quote['final_amount'], $current['final_amount']);
        $response = $this->checkout(['expected_amount' => $quote['final_amount'], 'quote_token' => $quote['quote_token']]);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('CHECKOUT_CHANGED', $response->getData(true)['code']);
        $this->assertSame(0, Order::count());
        $this->assertEquals(10, $item->fresh()->stock_quantity);
        $this->db->table('user_addresses')->where('id', 1)->update(['address_line' => null, 'lat' => 20.001]);
        $this->assertSame(409, $this->checkout(['quote_token' => $quote['quote_token']])->getStatusCode());
    }

    public function testQuoteTokenBindsLinePricesTaxQuantityAndVariantsEvenWithSameTotal(): void
    {
        $item = $this->cart(['price' => 100, 'gst_percent' => 0]);
        $quote = $this->currentQuote();
        $item->update(['price' => 50]);
        CartItem::query()->update(['quantity' => 4]);
        $this->assertEquals($quote['final_amount'], $this->currentQuote()['final_amount']);
        $response = $this->checkout(['quote_token' => $quote['quote_token']]);
        $this->assertSame(409, $response->getStatusCode());
        CartItem::query()->update(['quantity' => 2]);
        $item->update(['price' => 100]);
        $variant = ItemVariant::create(['item_id' => $item->id, 'price' => 100, 'gst_percent' => 0]);
        CartItem::query()->update(['variant_id' => $variant->id]);
        $this->assertEquals($quote['final_amount'], $this->currentQuote()['final_amount']);
        $this->assertSame(409, $this->checkout(['quote_token' => $quote['quote_token']])->getStatusCode());
    }

    public function testQuoteTokenIsDeterministicTamperResistantAndIdempotencyRetrySurvivesChangedState(): void
    {
        $this->cart();
        $quote = $this->currentQuote();
        $this->assertSame($quote['quote_token'], $this->currentQuote()['quote_token']);
        $bad = $this->checkout(['quote_token' => 'v1.' . str_repeat('0', 64)]);
        $this->assertSame(409, $bad->getStatusCode());
        $input = ['address_id' => 1, 'payment_method' => 'cod', 'expected_amount' => $quote['final_amount'],
            'quote_token' => $quote['quote_token'], 'idempotency_key' => 'token-replay-key-123456'];
        $response = (new OrderController)->createOrder($this->request($input));
        $this->assertSame(201, $response->getStatusCode(), $response->getContent());
        $this->db->table('user_addresses')->where('id', 1)->update(['address_line' => 'Changed after order']);
        $this->cart();
        $response = (new OrderController)->createOrder($this->request($input));
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertSame(1, Order::count());
        $this->assertSame(1, CartItem::count());
    }

    public function testQuoteTokenBindsFullQuoteEvenWhenWalletKeepsFinalAmountZero(): void
    {
        $item = $this->cart();
        AppUser::find(1)->getOrCreateWallet()->update(['balance' => 1000]);
        $quote = $this->currentQuote(['use_wallet' => true]);
        $this->assertEquals(0, $quote['final_amount']);
        $item->update(['price' => 110]);
        $current = $this->currentQuote(['use_wallet' => true]);
        $this->assertEquals(0, $current['final_amount']);
        $this->assertNotEquals($quote['wallet_used'], $current['wallet_used']);
        $response = $this->checkout(['use_wallet' => true, 'expected_amount' => 0, 'quote_token' => $quote['quote_token']]);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('CHECKOUT_CHANGED', $response->getData(true)['code']);
        $this->assertEquals(1000, AppUser::find(1)->wallet->balance);
        $this->assertSame(0, $this->db->table('wallet_transactions')->count());
    }

    public function testCustomerCancellationRetiresAssignmentAndReleasesCapacityExactlyOnce(): void
    {
        $item = $this->cart();
        $this->assertSame(201, $this->checkout()->getStatusCode());
        $order = Order::first();
        $this->db->table('delivery_boys')->insert(['id' => 1, 'current_active_orders' => 2]);
        $this->db->table('delivery_assignments')->insert(['order_id' => $order->id, 'delivery_boy_id' => 1, 'status' => 'accepted']);
        for ($i = 0; $i < 2; $i++) {
            $response = (new OrderController)->cancelOrder($this->request(['cancel_reason_id' => 1]), $order->id);
            $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        }
        $this->assertSame('cancelled', $this->db->table('delivery_assignments')->value('status'));
        $this->assertEquals(1, $this->db->table('delivery_boys')->value('current_active_orders'));
        $this->assertEquals(10, $item->fresh()->stock_quantity);
        $this->assertSame(1, $this->db->table('delivery_timeline')->where('status', 'cancelled')->count());
    }

    public function testCustomerCapturedOnlineCancellationIsBlockedWithoutWrites(): void
    {
        $item = $this->cart();
        $this->assertSame(201, $this->checkout()->getStatusCode());
        $order = Order::first();
        $order->update(['payment_method' => 'online', 'payment_status' => 'paid', 'payment_reference' => 'captured-123']);
        $this->db->table('delivery_boys')->insert(['id' => 1, 'current_active_orders' => 1]);
        $this->db->table('delivery_assignments')->insert(['order_id' => $order->id, 'delivery_boy_id' => 1, 'status' => 'assigned']);
        $response = (new OrderController)->cancelOrder($this->request(['cancel_reason_id' => 1]), $order->id);
        $this->assertSame(409, $response->getStatusCode(), $response->getContent());
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame('assigned', $this->db->table('delivery_assignments')->value('status'));
        $this->assertEquals(1, $this->db->table('delivery_boys')->value('current_active_orders'));
        $this->assertEquals(8, $item->fresh()->stock_quantity);
        $this->assertSame(0, $this->db->table('delivery_timeline')->where('status', 'cancelled')->count());
        $this->assertSame(0, $this->db->table('wallet_transactions')->count());
    }
}
