<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\MenuBundle\Matcher\Voter;

use ChamberOrchestra\MenuBundle\Exception\InvalidArgumentException;
use ChamberOrchestra\MenuBundle\Menu\Item;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

class RouteVoter implements VoterInterface, ResetInterface
{
    private ?Request $lastRequest = null;
    private ?string $lastRoute = null;
    private ?string $matchedPattern = null;
    /** @var array<string, mixed> */
    private array $lastRouteParams = [];

    public function __construct(private readonly RequestStack $stack)
    {
    }

    public function reset(): void
    {
        $this->lastRequest = null;
        $this->lastRoute = null;
        $this->matchedPattern = null;
        $this->lastRouteParams = [];
    }

    public function matchItem(Item $item): ?bool
    {
        $request = $this->stack->getCurrentRequest();
        if (null === $request) {
            return null;
        }

        if ($this->lastRequest !== $request) {
            $this->lastRequest = $request;
            $this->matchedPattern = null;
            /** @var string|null $route */
            $route = $request->attributes->get('_route');
            $this->lastRoute = $route;
            /** @var array<string, mixed> $routeParams */
            $routeParams = $request->attributes->get('_route_params', []);
            $this->lastRouteParams = $routeParams;
        }

        if (null === $this->lastRoute) {
            return null;
        }

        /** @var list<mixed> $routes */
        $routes = (array) $item->getOption('routes', []);

        foreach ($routes as $testedRoute) {
            if (\is_string($testedRoute)) {
                if (\preg_match('/^'.$testedRoute.'$/', $this->lastRoute)) {
                    return true;
                }
                continue;
            }

            if (!\is_array($testedRoute)) {
                throw new InvalidArgumentException('Routes extra items must be strings or arrays.');
            }

            /** @var array{route?: string, route_params?: array<string, mixed>} $testedRoute */
            if (!isset($testedRoute['route'])) {
                throw new InvalidArgumentException('Routes extra items must have a "route" or "pattern" key.');
            }

            /** @var string $pattern */
            $pattern = $testedRoute['route'];
            // A list of links can share one route with different parameters.
            if ($pattern !== $this->matchedPattern) {
                if (!\preg_match('/^'.$pattern.'$/', $this->lastRoute)) {
                    continue;
                }
                $this->matchedPattern = $pattern;
            }
            if (!isset($testedRoute['route_params']) || $this->matchesParameters($testedRoute['route_params'])) {
                return true;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $testedParams */
    private function matchesParameters(array $testedParams): bool
    {
        $routeParams = $this->lastRouteParams;
        foreach ($testedParams as $name => $value) {
            if (!isset($routeParams[$name]) || $routeParams[$name] !== $value) {
                return false;
            }
        }

        return true;
    }
}
