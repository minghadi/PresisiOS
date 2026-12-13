<?php
namespace App;

use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => $_ENV['APP_SECRET'] ?? 'local-session-storage',
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'session' => ['cookie_httponly' => true, 'cookie_samesite' => 'strict', 'cookie_secure' => 'auto', 'cookie_lifetime' => 43200, 'gc_maxlifetime' => 43200, 'name' => 'kamalaya_symfony'],
            'trusted_hosts' => ['^localhost$', '^127\\.0\\.0\\.1$'],
        ]);
        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->load('App\\', __DIR__.'/')->exclude([__DIR__.'/Kernel.php']);
        $services->set(ApiController::class)->public()->tag('controller.service_arguments');
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('api', '/api/{path}')->controller([ApiController::class, 'handle'])->requirements(['path' => '.+'])->methods(['GET', 'POST']);
    }
}
