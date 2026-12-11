<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Twig;

use ChamberOrchestra\MenuBundle\Menu\MenuBuilder;
use ChamberOrchestra\MenuBundle\Navigation\ClosureNavigation;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Tests\Integrational\TwigKernel;
use Twig\Environment;

/**
 * render_menu(), menu_get() and menu_breadcrumbs() through the real Twig of a Symfony kernel (routing, security, strict variables), with a real menu template.
 * The same scenarios run on the stable Twig 3 and on the Twig 4 beta.
 */
final class MenuRenderTest extends KernelTestCase
{
    private const string EVIL = '<img src=x onerror=alert(1)>';

    protected static function getKernelClass(): string
    {
        return TwigKernel::class;
    }

    private function twig(string $route = 'post', array $params = ['id' => '5']): Environment
    {
        self::bootKernel(['debug' => true]);
        $request = Request::create('/posts/5');
        $request->attributes->set('_route', $route);
        $request->attributes->set('_route_params', $params);
        self::getContainer()->get('request_stack')->push($request);

        /** @var Environment $twig */
        $twig = self::getContainer()->get('test.twig');

        return $twig;
    }

    private static function navigation(): ClosureNavigation
    {
        return new ClosureNavigation(static function (MenuBuilder $b): void {
            $b->add('home', ['label' => 'Home', 'route' => 'home', 'icon' => 'fa-home']);
            $b->add('posts', ['label' => self::EVIL, 'route' => 'posts', 'attr' => ['title' => '"><script>alert(2)</script>']])
                ->children()
                    ->add('post', ['label' => 'Post & <b>more</b>', 'route' => 'post', 'route_params' => ['id' => '5'], 'routes' => [['route' => 'post']]])
                ->end();
            $b->add('admin', ['label' => 'Admin', 'route' => 'home', 'roles' => ['ROLE_ADMIN']]);
        });
    }

    #[Test]
    public function renderMenuUsesTheTemplateTheRouterTheMatcherAndTheAccessor(): void
    {
        $html = $this->twig()->createTemplate('{{ render_menu(nav) }}')->render(['nav' => self::navigation()]);

        self::assertStringStartsWith('<ul', \ltrim($html));
        self::assertStringContainsString('href="/"', $html);
        self::assertStringContainsString('href="/posts/5"', $html);
        self::assertStringContainsString('<i class="fa-home"></i>', $html);
        // the current item and its ancestor are marked, an item that needs a role the user has not is not shown
        self::assertMatchesRegularExpression('#<li class="ancestor">\s*<a[^>]*href="/posts"#', $html);
        self::assertMatchesRegularExpression('#<li class="active">\s*<a href="/posts/5"#', $html);
        self::assertStringNotContainsString('Admin', $html);
    }

    #[Test]
    public function theResultOfRenderMenuIsHtmlAndEveryValueInsideIsText(): void
    {
        $html = $this->twig()->createTemplate('{{ render_menu(nav, "@App/menu.html.twig", {attr: {class: bad}}) }}')->render(['nav' => self::navigation(), 'bad' => '"><script>alert(3)</script>']);

        // not escaped a second time: the markup of the template is markup
        self::assertStringNotContainsString('&lt;ul', $html);
        self::assertStringNotContainsString('&lt;li', $html);
        // the values are text, once
        foreach (['<img src=x', '<script>', '<b>more</b>'] as $raw) {
            self::assertStringNotContainsString($raw, $html);
        }
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
        self::assertStringContainsString('Post &amp; &lt;b&gt;more&lt;/b&gt;', $html);
    }

    #[Test]
    public function menuGetAndBreadcrumbsGiveTheItems(): void
    {
        $twig = $this->twig();
        $out = $twig->createTemplate('{{ menu_get(nav).children|length }}|{% for item in menu_breadcrumbs(nav) %}{{ item.name }},{% endfor %}')->render(['nav' => self::navigation()]);

        self::assertSame('3|posts,post,', $out);
    }
}
