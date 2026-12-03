<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\UserController;
use App\Models\AppUser;
use App\Models\UserAddress;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Routing\ResponseFactory as ResponseFactoryContract;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\ResponseFactory;
use Illuminate\Support\Facades\Facade;
use Illuminate\Validation\DatabasePresenceVerifier;
use Illuminate\Validation\ValidationServiceProvider;
use Mockery;
use PHPUnit\Framework\TestCase;

/** Isolated SQLite tests: never connect to the application's/live database. */
class CustomerAddressOwnershipTest extends TestCase
{
    private Capsule $db;
    private UserController $controller;
    private $previousContainer;
    private $previousFacadeApplication;
    private $previousResolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $this->previousResolver = \Illuminate\Database\Eloquent\Model::getConnectionResolver();
        $app = new Container();
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $app->instance('config', new Repository());
        $app->instance('translator', new \Illuminate\Translation\Translator(
            new \Illuminate\Translation\ArrayLoader(), 'en'
        ));
        $this->db = new Capsule($app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->bootEloquent();
        $app->instance('db', $this->db->getDatabaseManager());
        (new ValidationServiceProvider($app))->register();
        $app['validator']->setPresenceVerifier(new DatabasePresenceVerifier($app['db']));
        $app->instance(ResponseFactoryContract::class, new ResponseFactory(
            Mockery::mock(ViewFactory::class), Mockery::mock(Redirector::class)
        ));
        $schema = $this->db->getConnection()->getSchemaBuilder();
        $schema->create('app_users', function (Blueprint $table) {
            $table->id();
        });
        $schema->create('user_addresses', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id');
            foreach (['label', 'address_line', 'city', 'state', 'pincode'] as $column) {
                $table->string($column)->nullable();
            }
            $table->float('lat')->nullable();
            $table->float('lng')->nullable();
            $table->boolean('is_default')->default(false);
        });
        $this->db->getConnection()->table('app_users')->insert([['id' => 1], ['id' => 2]]);
        UserAddress::create(['user_id' => 2, 'address_line' => 'Private', 'is_default' => true]);
        $this->controller = new UserController();
    }

    protected function tearDown(): void
    {
        $this->db->getConnection()->disconnect();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacadeApplication);
        Container::setInstance($this->previousContainer);
        if ($this->previousResolver !== null) {
            \Illuminate\Database\Eloquent\Model::setConnectionResolver($this->previousResolver);
        } else {
            \Illuminate\Database\Eloquent\Model::unsetConnectionResolver();
        }
        Mockery::close();
        parent::tearDown();
    }

    private function request(array $data = []): Request
    {
        $request = Request::create('/', 'POST', $data);
        $user = new AppUser();
        $user->id = 1;
        $request->setUserResolver(fn () => $user);
        return $request;
    }

    public function test_cannot_list_another_customers_addresses(): void
    {
        self::assertSame(403, $this->controller->listAddresses($this->request(), 2)->getStatusCode());
    }

    public function test_cannot_update_another_customers_address(): void
    {
        $this->expectException(ModelNotFoundException::class);
        $this->controller->updateAddress($this->request(['city' => 'Changed']), 1);
    }

    public function test_cannot_delete_another_customers_address(): void
    {
        $this->expectException(ModelNotFoundException::class);
        $this->controller->deleteAddress($this->request(), 1);
    }

    public function test_cannot_set_another_customers_default_address(): void
    {
        $this->expectException(ModelNotFoundException::class);
        $this->controller->setDefaultAddress($this->request(), 1);
    }

    public function test_creation_ignores_spoofed_user_id(): void
    {
        $response = $this->controller->addAddress($this->request([
            'user_id' => 2, 'address_line' => 'My address', 'city' => 'Betul',
            'state' => 'MP', 'pincode' => '460001', 'is_default' => true,
        ]));
        self::assertSame(201, $response->getStatusCode());
        self::assertSame(1, (int) $response->getData(true)['data']['user_id']);
        self::assertTrue(UserAddress::findOrFail(1)->is_default);
    }

    public function test_owner_can_list_update_and_delete_address(): void
    {
        $address = UserAddress::create(['user_id' => 1, 'city' => 'Betul']);
        self::assertCount(1, $this->controller->listAddresses($this->request(), 1)->getData(true)['data']);
        $response = $this->controller->updateAddress($this->request(['city' => 'Bhopal']), $address->id);
        self::assertSame('Bhopal', $response->getData(true)['data']['city']);
        $this->controller->setDefaultAddress($this->request(), $address->id);
        self::assertTrue($address->fresh()->is_default);
        $this->controller->deleteAddress($this->request(), $address->id);
        self::assertNull($address->fresh());
    }

    public function test_update_cannot_erase_required_destination_fields(): void
    {
        $address = UserAddress::create(['user_id' => 1, 'city' => 'Betul']);
        $response = $this->controller->updateAddress($this->request(['city' => null]), $address->id);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame('Betul', $address->fresh()->city);
    }
}
