<?php

declare(strict_types=1);

namespace Ipwho\Symfony\EventListener;

use Closure;
use Ipwho\Symfony\Attribute\AllowCountries;
use Ipwho\Symfony\Attribute\BlockCountries;
use Ipwho\Symfony\Attribute\CountryRule;
use Ipwho\Symfony\Event\CountryRefusedEvent;
use Ipwho\Symfony\IpInfo;
use Ipwho\Symfony\Visitor;
use ReflectionAttribute;
use ReflectionClass;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/** Looks up each visitor and applies the country rules. */
final class IpwhoSubscriber implements EventSubscriberInterface
{
    /** @var list<CountryRule> */
    private readonly array $appRules;

    /**
     * @param  list<string>  $block
     * @param  list<string>|null  $allow
     */
    public function __construct(
        private readonly Visitor $visitor,
        private readonly EventDispatcherInterface $dispatcher,
        array $block,
        ?array $allow,
        private readonly string $unknown,
        private readonly int $status,
    ) {
        $rules = $block === [] ? [] : [new BlockCountries($block)];

        if ($allow !== null) {
            $rules[] = new AllowCountries($allow);
        }

        $this->appRules = $rules;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // After the router (32), before the firewall (8).
            KernelEvents::REQUEST => ['onKernelRequest', 10],
            // Early, so the controller seen is the one the route points to.
            KernelEvents::CONTROLLER => ['onKernelController', 128],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (! $event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $visitor = $this->visitor->of($request);
        // The firewall answers a login before its controller is reached, so
        // the rules of the controller the route names are applied here too.
        $rules = [...$this->appRules, ...$this->routedRules($request->attributes->get('_controller'))];

        if (($response = $this->refusal($request, $visitor, $rules)) !== null) {
            $event->setResponse($response);
        }
    }

    /**
     * Attribute rules follow the controller, not the path, so no spelling of a
     * URL gets round them. Sub-requests are checked too.
     */
    public function onKernelController(ControllerEvent $event): void
    {
        $rules = $this->rulesFor($event);

        if ($rules === []) {
            return;
        }

        $request = $event->getRequest();
        $response = $this->refusal($request, $this->visitor->of($request), $rules);

        if ($response !== null) {
            $event->setController(static fn (): Response => $response);
            // No later listener may put the controller back.
            $event->stopPropagation();
        }
    }

    /** @return list<CountryRule> */
    private function rulesFor(ControllerEvent $event): array
    {
        $rules = [
            ...$event->getAttributes(BlockCountries::class),
            ...$event->getAttributes(AllowCountries::class),
        ];

        // Symfony does not read a parent class's attributes. A rule on a base
        // controller must still hold, so they are read here.
        $class = $this->controllerClass($event->getController());

        while ($class !== null && ($class = $class->getParentClass() ?: null) !== null) {
            foreach ($class->getAttributes(CountryRule::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                $rules[] = $attribute->newInstance();
            }
        }

        return $rules;
    }

    /**
     * Read without creating the controller, so only a route that names its
     * controller by class is covered. onKernelController() covers the rest.
     *
     * @return list<CountryRule>
     */
    private function routedRules(mixed $controller): array
    {
        [$class, $method] = match (true) {
            is_string($controller) => explode('::', $controller, 2) + [1 => '__invoke'],
            is_array($controller) => $controller + [null, null],
            default => [null, null],
        };

        if (! is_string($class) || ! is_string($method) || ! class_exists($class) || ! method_exists($class, $method)) {
            return [];
        }

        $rules = [];
        $class = new ReflectionClass($class);
        $reflections = [$class->getMethod($method)];

        do {
            $reflections[] = $class;
        } while (($class = $class->getParentClass()) !== false);

        foreach ($reflections as $reflection) {
            foreach ($reflection->getAttributes(CountryRule::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                $rules[] = $attribute->newInstance();
            }
        }

        return $rules;
    }

    /** @return ReflectionClass<object>|null */
    private function controllerClass(callable $controller): ?ReflectionClass
    {
        return match (true) {
            is_array($controller) => new ReflectionClass($controller[0]),
            is_string($controller) && str_contains($controller, '::') => new ReflectionClass(explode('::', $controller)[0]),
            is_object($controller) && ! $controller instanceof Closure => new ReflectionClass($controller),
            default => null,
        };
    }

    /** @param list<CountryRule> $rules */
    private function refusal(Request $request, IpInfo $visitor, array $rules): ?Response
    {
        foreach ($rules as $rule) {
            if (! $rule->refuses($visitor->countryCode, $this->unknown)) {
                continue;
            }

            $event = new CountryRefusedEvent($request, $visitor, new Response(
                'Sorry, this is not available in your country.',
                $rule->status ?? $this->status,
                ['Content-Type' => 'text/plain; charset=UTF-8'],
            ));
            $this->dispatcher->dispatch($event);

            $response = $event->getResponse();
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        }

        return null;
    }
}
