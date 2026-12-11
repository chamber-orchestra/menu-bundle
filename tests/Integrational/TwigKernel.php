<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational;

use ChamberOrchestra\MenuBundle\ChamberOrchestraMenuBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * The kernel of the Twig render tests: the real Twig of Symfony (routing, security) in the debug mode (strict variables) with the menu extension.
 */
final class TwigKernel extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new TwigBundle(), new SecurityBundle(), new ChamberOrchestraMenuBundle()];
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'test_secret', 'test' => true, 'http_method_override' => false, 'router' => ['utf8' => true]]);
        $container->extension('twig', ['strict_variables' => true, 'paths' => [__DIR__.'/Twig/templates' => 'App']]);
        $container->extension('security', [
            'role_hierarchy' => [],
            'providers' => ['memory' => ['memory' => null]],
            'firewalls' => ['main' => ['lazy' => true, 'provider' => 'memory']],
        ]);
        $container->extension('chamber_orchestra_menu', ['default_template' => '@App/menu.html.twig']);
        $container->services()->alias('test.twig', 'twig')->public();
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        foreach (['home' => '/', 'posts' => '/posts', 'post' => '/posts/{id}'] as $name => $path) {
            $routes->add($name, $path)->controller('kernel::index');
        }
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 2);
    }

    public function getCacheDir(): string
    {
        return \sys_get_temp_dir().'/chamber_orchestra_menu_twig_test/cache/'.\md5(__FILE__);
    }

    public function getLogDir(): string
    {
        return \sys_get_temp_dir().'/chamber_orchestra_menu_twig_test/log';
    }
}
