<?php

declare(strict_types=1);

namespace Ipwho\Symfony\ArgumentResolver;

use Ipwho\Symfony\IpInfo;
use Ipwho\Symfony\Visitor;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

/** Lets a controller ask for an IpInfo argument. */
final class IpInfoValueResolver implements ValueResolverInterface
{
    public function __construct(private readonly Visitor $visitor) {}

    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        return $argument->getType() === IpInfo::class ? [$this->visitor->of($request)] : [];
    }
}
