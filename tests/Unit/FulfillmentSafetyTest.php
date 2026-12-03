<?php

namespace Tests\Unit;

use App\Models\{DeliveryBoy, Order};
use App\Services\{FulfillmentCashService, FulfillmentService};
use Illuminate\Config\Repository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

class FulfillmentSafetyTest extends TestCase
{
    private Capsule $db;

    protected function setUp(): void
    {
        $app = new Application(dirname(__DIR__, 2));
        $app->instance('config', new Repository(['database' => []]));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $this->db = new Capsule($app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->db->setAsGlobal();
        $this->db->setEventDispatcher(new \Illuminate\Events\Dispatcher($app));
        $this->db->bootEloquent();
        \Illuminate\Database\Eloquent\Model::clearBootedModels();
        $app->instance('db', $this->db->getDatabaseManager());
        $s = $this->db->schema();
        $s->create('orders', function (Blueprint $t) {
            $t->id(); $t->integer('user_id')->default(1); $t->integer('shop_id')->default(1);
            $t->string('status')->default('pending'); $t->string('payment_method')->default('cod'); $t->string('payment_status')->default('pending');
            $t->string('payment_reference')->nullable(); $t->decimal('wallet_used')->default(0); $t->decimal('final_amount')->default(100);
            $t->integer('cancel_reason_id')->nullable(); $t->string('cancel_remark')->nullable(); $t->timestamps();
        });
        $s->create('delivery_assignments', function (Blueprint $t) {
            $t->id(); $t->integer('order_id'); $t->integer('delivery_boy_id')->default(1); $t->string('status')->default('assigned'); $t->integer('attempts')->default(1);
            foreach (['assigned_at', 'accepted_at', 'picked_at', 'delivered_at', 'rejected_at', 'expected_delivery'] as $c) $t->timestamp($c)->nullable();
            $t->integer('reject_reason_id')->nullable(); $t->string('reject_remark')->nullable(); $t->timestamps();
        });
        $s->create('delivery_boys', function (Blueprint $t) {
            $t->id(); $t->string('status')->default('online'); $t->boolean('is_verified')->default(true); $t->boolean('has_pending_submission')->default(false);
            $t->integer('current_active_orders')->default(1); $t->integer('max_active_orders')->default(5); $t->decimal('wallet_collected')->default(0); $t->timestamps();
        });
        $s->create('delivery_earnings', function (Blueprint $t) {
            $t->id(); $t->integer('order_id'); $t->integer('delivery_boy_id'); $t->decimal('base_earning'); $t->decimal('net_earning'); $t->boolean('is_paid');
        });
        $s->create('delivery_timeline', function (Blueprint $t) { $t->id(); $t->integer('order_id'); $t->string('status'); $t->string('message'); $t->timestamp('created_at'); });
        $s->create('app_settings', function (Blueprint $t) { $t->id(); $t->string('key'); $t->string('value'); });
        $s->create('app_users', function (Blueprint $t) { $t->id(); $t->timestamps(); });
        $s->create('wallets', function (Blueprint $t) { $t->id(); $t->integer('user_id'); $t->decimal('balance')->default(0); $t->timestamps(); });
        $s->create('wallet_transactions', function (Blueprint $t) {
            $t->id(); $t->integer('wallet_id'); $t->integer('user_id'); $t->integer('reference_id'); $t->string('reference_type'); $t->string('type'); $t->string('note'); $t->string('description')->nullable(); $t->decimal('amount'); $t->decimal('balance_after');
        });
        $s->create('items', function (Blueprint $t) { $t->id(); $t->integer('stock_quantity')->default(0); $t->timestamps(); $t->softDeletes(); });
        $s->create('order_items', function (Blueprint $t) { $t->id(); $t->integer('order_id'); $t->integer('item_id'); $t->integer('quantity'); $t->text('item'); });
        $s->create('delivery_cash_submissions', function (Blueprint $t) {
            $t->id(); $t->integer('delivery_boy_id'); $t->decimal('amount'); $t->string('status')->default('pending'); $t->string('submission_date')->nullable(); $t->string('admin_notes')->nullable(); $t->timestamp('verified_at')->nullable(); $t->timestamps();
        });
        $this->db->table('app_users')->insert(['id' => 1]);
        $this->db->table('wallets')->insert(['user_id' => 1, 'balance' => 0]);
        $this->db->table('delivery_boys')->insert(['id' => 1]);
    }

    private function order(array $attributes = [], string $assignment = 'assigned'): Order
    {
        $order = Order::create($attributes + ['user_id' => 1, 'shop_id' => 1, 'status' => 'pending', 'payment_method' => 'cod', 'payment_status' => 'pending', 'wallet_used' => 0, 'final_amount' => 100]);
        $this->db->table('delivery_assignments')->insert(['order_id' => $order->id, 'delivery_boy_id' => 1, 'status' => $assignment, 'assigned_at' => now()->subHours(4)]);
        return $order;
    }

    private function conflict(callable $action, int $status = 409): void
    {
        try { $action(); $this->fail('Unsafe operation succeeded.'); }
        catch (HttpException $e) { $this->assertSame($status, $e->getStatusCode()); }
    }

    public function test_delivery_replay_posts_cash_and_earnings_once(): void
    {
        $o = $this->order(['status' => 'out_for_delivery'], 'picked');
        FulfillmentService::transition($o->id, 'delivered', 1);
        FulfillmentService::transition($o->id, 'delivered', 1);
        $this->assertSame(1, $this->db->table('delivery_earnings')->count());
        $this->assertEquals(100, DeliveryBoy::find(1)->wallet_collected);
        $this->assertSame(0, DeliveryBoy::find(1)->current_active_orders);
        $this->assertSame('paid', $o->fresh()->payment_status);
        $this->conflict(fn () => FulfillmentService::transition($o->id, 'picked', 1));
        $this->conflict(fn () => FulfillmentService::cancel($o->id));
    }

    public function test_wallet_delivery_never_posts_cod_cash(): void
    {
        $o = $this->order(['status' => 'out_for_delivery', 'payment_method' => 'wallet', 'payment_status' => 'paid', 'wallet_used' => 100, 'final_amount' => 0], 'picked');
        FulfillmentService::transition($o->id, 'delivered', 1);
        FulfillmentService::transition($o->id, 'delivered', 1);
        $this->assertEquals(0, DeliveryBoy::find(1)->wallet_collected);
        $this->assertSame(1, $this->db->table('delivery_earnings')->count());
    }

    public function test_picked_assignment_blocks_cancellation_even_if_order_state_is_stale(): void
    {
        $o = $this->order(['status' => 'preparing'], 'picked');
        $this->conflict(fn () => FulfillmentService::cancel($o->id));
        $this->assertSame('preparing', $o->fresh()->status);
        $this->assertSame('picked', $this->db->table('delivery_assignments')->value('status'));
    }

    public function test_missing_charged_wallet_fails_closed_without_cancelling(): void
    {
        $o = $this->order(['payment_method' => 'wallet', 'payment_status' => 'paid', 'wallet_used' => 100]);
        $this->db->table('wallets')->delete();
        try { FulfillmentService::cancel($o->id); $this->fail('Missing charged wallet must fail.'); }
        catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            $this->assertSame('pending', $o->fresh()->status);
            $this->assertSame('assigned', $this->db->table('delivery_assignments')->value('status'));
        }
    }

    public function test_cancelled_order_cannot_be_resurrected_or_assigned(): void
    {
        $o = $this->order(['status' => 'cancelled']);
        foreach (['accepted', 'picked', 'delivered'] as $target) $this->conflict(fn () => FulfillmentService::transition($o->id, $target, 1));
        $this->conflict(fn () => FulfillmentService::transition($o->id, 'confirmed', null, 1));
        $this->conflict(fn () => FulfillmentService::assign($o->id, 1));
        $this->assertSame(0, $this->db->table('delivery_earnings')->count());
    }

    public function test_cancel_refunds_and_restocks_only_reserved_lines_once(): void
    {
        $o = $this->order(['payment_method' => 'wallet', 'payment_status' => 'paid', 'wallet_used' => 100, 'final_amount' => 0]);
        $this->db->table('items')->insert(['id' => 1, 'stock_quantity' => 4, 'deleted_at' => now()]);
        $this->db->table('order_items')->insert([
            ['order_id' => $o->id, 'item_id' => 1, 'quantity' => 2, 'item' => '{"inventory_reserved":true}'],
            ['order_id' => $o->id, 'item_id' => 1, 'quantity' => 7, 'item' => '{}'],
        ]);
        FulfillmentService::cancel($o->id, [], 1);
        FulfillmentService::cancel($o->id, [], 1);
        $this->assertEquals(100, $this->db->table('wallets')->value('balance'));
        $this->assertSame(1, $this->db->table('wallet_transactions')->count());
        $this->assertSame(6, $this->db->table('items')->value('stock_quantity'));
        $this->assertFalse(json_decode($this->db->table('order_items')->orderBy('id')->value('item'), true)['inventory_reserved']);
        $this->assertSame('refunded', $o->fresh()->payment_status);
        $this->assertSame('cancelled', $this->db->table('delivery_assignments')->value('status'));
        $this->assertSame(0, DeliveryBoy::find(1)->current_active_orders);
    }

    public function test_online_fulfillment_and_captured_cancel_fail_closed(): void
    {
        foreach (['pending', 'paid'] as $payment) {
            $o = $this->order(['payment_method' => 'online', 'payment_status' => $payment]);
            $this->conflict(fn () => FulfillmentService::transition($o->id, 'accepted', 1));
            $this->conflict(fn () => FulfillmentService::transition($o->id, 'confirmed', null, 1));
            if ($payment === 'paid') $this->conflict(fn () => FulfillmentService::cancel($o->id));
        }
        $this->assertSame(0, $this->db->table('wallet_transactions')->count());
    }

    public function test_timeout_rechecks_assignment_instead_of_using_scan_snapshot(): void
    {
        $o = $this->order();
        $cutoff = now()->subHours(3);
        FulfillmentService::transition($o->id, 'accepted', 1);
        $this->assertNull(FulfillmentService::cancel($o->id, [], null, $cutoff));
        $this->assertSame('confirmed', $o->fresh()->status);
        $this->assertSame(1, DeliveryBoy::find(1)->current_active_orders);
    }

    public function test_courier_cannot_skip_pickup_or_mutate_another_assignment(): void
    {
        $o = $this->order();
        $this->conflict(fn () => FulfillmentService::transition($o->id, 'delivered', 1));
        $this->conflict(fn () => FulfillmentService::transition($o->id, 'picked', 1));
        $this->conflict(fn () => FulfillmentService::transition($o->id, 'accepted', 99), 403);
        $this->assertSame('pending', $o->fresh()->status);
        $this->assertSame(0, $this->db->table('delivery_earnings')->count());
    }

    public function test_accept_does_not_regress_vendor_preparation_and_reject_is_idempotent(): void
    {
        $o = $this->order(['status' => 'preparing']);
        FulfillmentService::transition($o->id, 'accepted', 1);
        $this->assertSame('preparing', $o->fresh()->status);
        $second = $this->order();
        FulfillmentService::transition($second->id, 'rejected', 1);
        FulfillmentService::transition($second->id, 'rejected', 1);
        $this->assertSame(0, DeliveryBoy::find(1)->current_active_orders);
    }

    public function test_rejected_cash_restores_debt_once_and_cannot_be_reapproved(): void
    {
        $id = $this->db->table('delivery_cash_submissions')->insertGetId(['delivery_boy_id' => 1, 'amount' => 100]);
        FulfillmentCashService::verify($id, 'rejected');
        FulfillmentCashService::verify($id, 'rejected');
        $this->conflict(fn () => FulfillmentCashService::verify($id, 'approved'));
        $this->assertEquals(100, DeliveryBoy::find(1)->wallet_collected);
        $this->assertFalse((bool) DeliveryBoy::find(1)->has_pending_submission);
    }

    public function test_approved_cash_does_not_restore_debt_and_cannot_be_rejected(): void
    {
        $id = $this->db->table('delivery_cash_submissions')->insertGetId(['delivery_boy_id' => 1, 'amount' => 100]);
        FulfillmentCashService::verify($id, 'approved');
        FulfillmentCashService::verify($id, 'approved');
        $this->conflict(fn () => FulfillmentCashService::verify($id, 'rejected'));
        $this->assertEquals(0, DeliveryBoy::find(1)->wallet_collected);
    }

    public function test_vendor_cannot_complete_and_other_shop_is_not_found(): void
    {
        $o = $this->order(['status' => 'out_for_delivery'], 'picked');
        $this->conflict(fn () => FulfillmentService::transition($o->id, 'delivered', null, 1));
        try { FulfillmentService::cancel($o->id, [], 2); $this->fail('Cross-shop access succeeded'); }
        catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) { $this->assertSame('out_for_delivery', $o->fresh()->status); }
    }

    public function test_assignment_cannot_reset_an_existing_active_or_completed_assignment(): void
    {
        $o = $this->order();
        $this->conflict(fn () => FulfillmentService::assign($o->id, 1));
        $this->assertSame(1, DeliveryBoy::find(1)->current_active_orders);
    }

    public function test_settlement_failure_rolls_back_cash_earning_and_state(): void
    {
        $o = $this->order(['status' => 'out_for_delivery'], 'picked');
        $this->db->schema()->drop('delivery_timeline');
        try { FulfillmentService::transition($o->id, 'delivered', 1); $this->fail('Missing timeline should fail.'); }
        catch (\Illuminate\Database\QueryException $e) {
            $this->assertSame('out_for_delivery', $o->fresh()->status);
            $this->assertSame('picked', $this->db->table('delivery_assignments')->value('status'));
            $this->assertEquals(0, DeliveryBoy::find(1)->wallet_collected);
            $this->assertSame(1, DeliveryBoy::find(1)->current_active_orders);
            $this->assertSame(0, $this->db->table('delivery_earnings')->count());
        }
    }

    public function test_cancellation_failure_rolls_back_refund_stock_and_assignment(): void
    {
        $o = $this->order(['payment_method' => 'wallet', 'payment_status' => 'paid', 'wallet_used' => 100]);
        $this->db->table('items')->insert(['id' => 1, 'stock_quantity' => 4]);
        $this->db->table('order_items')->insert(['order_id' => $o->id, 'item_id' => 1, 'quantity' => 2, 'item' => '{"inventory_reserved":true}']);
        $this->db->schema()->drop('delivery_timeline');
        try { FulfillmentService::cancel($o->id); $this->fail('Missing timeline should fail.'); }
        catch (\Illuminate\Database\QueryException $e) {
            $this->assertSame('pending', $o->fresh()->status);
            $this->assertSame(4, $this->db->table('items')->value('stock_quantity'));
            $this->assertTrue(json_decode($this->db->table('order_items')->value('item'), true)['inventory_reserved']);
            $this->assertSame(0, $this->db->table('wallet_transactions')->count());
            $this->assertSame('assigned', $this->db->table('delivery_assignments')->value('status'));
            $this->assertSame(1, DeliveryBoy::find(1)->current_active_orders);
        }
    }

    public function test_partial_wallet_refund_does_not_claim_external_refund(): void
    {
        $o = $this->order(['payment_method' => 'online', 'payment_status' => 'pending', 'wallet_used' => 20, 'final_amount' => 80]);
        FulfillmentService::cancel($o->id);
        $this->assertEquals(20, $this->db->table('wallets')->value('balance'));
        $this->assertSame('pending', $o->fresh()->payment_status);
    }

    public function test_captured_reference_blocks_cancel_even_with_pending_status(): void
    {
        $o = $this->order(['payment_method' => 'online', 'payment_reference' => 'capture-123']);
        $this->conflict(fn () => FulfillmentService::cancel($o->id));
        $this->assertSame('pending', $o->fresh()->status);
        $this->assertSame('assigned', $this->db->table('delivery_assignments')->value('status'));
    }

    public function test_vendor_admin_global_api_routes_are_not_registered(): void
    {
        $routes = file_get_contents(dirname(__DIR__, 2) . '/routes/api.php');
        $this->assertStringNotContainsString("Route::prefix('admin/delivery-wallet')", $routes);
        $this->assertStringNotContainsString("[DeliveryController::class, 'manualAssign']", $routes);
        $this->assertStringNotContainsString("[DeliveryController::class, 'autoAssign']", $routes);
        $this->assertStringNotContainsString("[CouponController::class, 'adminCreate']", $routes);
        $this->assertStringContainsString("Route::post('/quote'", $routes);
        $app = Facade::getFacadeApplication();
        $router = new \Illuminate\Routing\Router(new \Illuminate\Events\Dispatcher($app), $app);
        $app->instance('router', $router);
        require dirname(__DIR__, 2) . '/routes/api.php';
        $registered = collect($router->getRoutes()->getRoutes())->map(fn ($r) => $r->uri());
        $this->assertTrue($registered->contains('orders/quote'));
        $this->assertFalse($registered->contains('delivery-ops/manual-assign'));
        $this->assertFalse($registered->contains('admin/coupons'));
        $this->assertFalse($registered->contains('admin/delivery-wallet/submissions/{id}/verify'));
    }

    public function test_shop_menu_returns_active_items_and_app_supported_active_variants(): void
    {
        $app = Facade::getFacadeApplication();
        $app->instance(\Illuminate\Contracts\Routing\ResponseFactory::class, new \Illuminate\Routing\ResponseFactory(
            $this->createMock(\Illuminate\Contracts\View\Factory::class), $this->createMock(\Illuminate\Routing\Redirector::class)
        ));
        $s = $this->db->schema();
        $s->create('app_owner_shops', function (Blueprint $t) { $t->id('shop_id'); $t->string('status'); $t->string('restaurant_name'); });
        $s->create('shop_images', function (Blueprint $t) { $t->id(); $t->integer('shop_id'); $t->string('image_path'); $t->integer('sort_order')->default(0); });
        $s->create('shop_schedules', function (Blueprint $t) { $t->id(); $t->integer('shop_id'); $t->integer('day_of_week'); });
        $s->create('shop_reviews', function (Blueprint $t) { $t->id(); $t->integer('shop_id'); $t->boolean('is_approved'); $t->integer('rating'); });
        $s->create('item_categories', function (Blueprint $t) { $t->id(); $t->string('category_name'); $t->string('image')->nullable(); $t->integer('sort_order')->default(0); $t->softDeletes(); });
        $s->create('item_subcategories', function (Blueprint $t) { $t->id(); $t->integer('category_id'); $t->string('name'); $t->string('image')->nullable(); $t->integer('sort_order')->default(0); $t->softDeletes(); });
        $s->table('items', function (Blueprint $t) {
            $t->integer('shop_id')->default(1); $t->integer('category_id')->default(1); $t->integer('subcategory_id')->default(1);
            $t->string('item_name')->default('Cake'); $t->string('status')->default('active'); $t->integer('display_order')->default(0);
            $t->decimal('price')->default(100); $t->decimal('offer_price')->nullable();
        });
        $s->create('item_variants', function (Blueprint $t) {
            $t->id(); $t->integer('item_id'); $t->string('label'); $t->decimal('price'); $t->decimal('offer_price')->nullable();
            $t->decimal('gst_percent')->nullable(); $t->boolean('is_default')->default(false); $t->string('status')->default('active');
        });
        $this->db->table('app_owner_shops')->insert(['shop_id' => 1, 'status' => 'active', 'restaurant_name' => 'Test Bakery']);
        $this->db->table('item_categories')->insert(['id' => 1, 'category_name' => 'Desserts']);
        $this->db->table('item_subcategories')->insert(['id' => 1, 'category_id' => 1, 'name' => 'Cakes']);
        $this->db->table('items')->insert([['id' => 1, 'status' => 'active', 'offer_price' => 0], ['id' => 2, 'status' => 'inactive', 'offer_price' => null]]);
        $this->db->table('item_variants')->insert([
            ['id' => 10, 'item_id' => 1, 'label' => 'Small', 'price' => 50, 'offer_price' => 0, 'gst_percent' => 5, 'is_default' => true, 'status' => 'active'],
            ['id' => 11, 'item_id' => 1, 'label' => 'Large', 'price' => 150, 'offer_price' => null, 'gst_percent' => null, 'is_default' => false, 'status' => 'active'],
            ['id' => 12, 'item_id' => 1, 'label' => 'Hidden', 'price' => 200, 'offer_price' => null, 'gst_percent' => 5, 'is_default' => false, 'status' => 'inactive'],
        ]);
        $data = (new \App\Http\Controllers\Api\ShopController)->shopMenu(1)->getData(true)['data'];
        $this->assertSame('Desserts', $data['menu'][0]['name']);
        $sub = $data['menu'][0]['subcategories'][0];
        $this->assertSame('Cakes', $sub['name']);
        $this->assertCount(1, $sub['items']);
        $item = $sub['items'][0];
        $this->assertSame(1, $item['id']);
        $this->assertEquals(100, $item['price']);
        $this->assertEquals(0, $item['offer_price']);
        $this->assertSame([10, 11], array_column($item['variants'], 'id'));
        $this->assertEquals(['id' => 10, 'label' => 'Small', 'price' => 50, 'offer_price' => 0, 'gst_percent' => 5, 'is_default' => true, 'status' => 'active'], $item['variants'][0]);
        $this->assertNull($item['variants'][1]['offer_price']);
        $this->assertArrayNotHasKey('final_price', $item);
    }
}
