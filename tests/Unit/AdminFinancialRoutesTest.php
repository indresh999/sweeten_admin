<?php

namespace Tests\Unit;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\Middlewares\RoleMiddleware;

class AdminFinancialRoutesTest extends TestCase
{
    private $previousContainer;
    private $previousFacade;
    private Container $app;

    protected function setUp(): void
    {
        $this->previousContainer = Container::getInstance();
        $this->previousFacade = Facade::getFacadeApplication();
        $this->app = new Container();
        Container::setInstance($this->app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        $this->app->instance('config', new Repository());
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacade);
        Container::setInstance($this->previousContainer);
    }

    public function test_admin_routes_and_privilege_management_require_admin_role(): void
    {
        $router = new Router(new Dispatcher($this->app), $this->app);
        $this->app->instance('router', $router);
        require dirname(__DIR__, 2) . '/routes/web.php';
        $checked = 0;
        foreach ($router->getRoutes() as $route) {
            $uri = ltrim($route->uri(), '/');
            if (!str_starts_with($uri, 'admin/') &&
                !preg_match('#^(role|permission|role-permission)(/|$)#', $uri)) {
                continue;
            }
            self::assertContains('auth', $route->middleware(), $uri);
            self::assertContains(RoleMiddleware::class . ':admin', $route->middleware(), $uri);
            if (str_contains($uri, 'delivery-charge/delete/') || str_contains($uri, 'platform-fee/delete/')) {
                self::assertSame(['DELETE'], $route->methods());
            }
            $checked++;
        }
        self::assertGreaterThan(50, $checked);
    }

    public function test_registered_non_admin_cannot_pass_financial_role_gate(): void
    {
        $this->auth(false);
        $this->expectException(UnauthorizedException::class);
        (new RoleMiddleware())->handle(Request::create('/admin/orders'), fn () => 'allowed', 'admin');
    }

    public function test_admin_can_pass_financial_role_gate(): void
    {
        $this->auth(true);
        self::assertSame('allowed', (new RoleMiddleware())->handle(
            Request::create('/admin/orders'), fn () => 'allowed', 'admin'
        ));
    }

    private function auth(bool $admin): void
    {
        $this->app->instance('auth', new class($admin) {
            public function __construct(private bool $admin) {}
            public function guard($guard) { return $this; }
            public function guest() { return false; }
            public function user() { return $this; }
            public function hasAnyRole(array $roles) { return $this->admin && $roles === ['admin']; }
        });
    }
}
