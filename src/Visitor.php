<?php

declare(strict_types=1);

namespace Ipwho\Symfony;

use Closure;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/** Answers "who is visiting" once per request. */
final class Visitor
{
    /** The request attribute that holds the answer. */
    public const ATTRIBUTE = '_ipwho';

    /** @param Closure(): LookupClient $client */
    public function __construct(
        private readonly Closure $client,
        private readonly RequestStack $requests,
        private readonly ?IpResolverInterface $resolver = null,
        private readonly ?SkipLookupInterface $skip = null,
    ) {}

    /**
     * The visitor of the request being handled. A sub-request gets the answer
     * of the main request: it is the same visitor.
     */
    public function of(Request $request): IpInfo
    {
        $main = $this->requests->getMainRequest() ?? $request;
        $visitor = $main->attributes->get(self::ATTRIBUTE);

        if (! $visitor instanceof IpInfo) {
            $visitor = $this->lookUp($main);
            $main->attributes->set(self::ATTRIBUTE, $visitor);
        }

        $request->attributes->set(self::ATTRIBUTE, $visitor);

        return $visitor;
    }

    /** A lookup never fails the request. Wrong settings and errors in your own services are not caught. */
    private function lookUp(Request $request): IpInfo
    {
        $client = ($this->client)();

        if ($this->skip?->skip($request)) {
            return new IpInfo(error: 'skipped');
        }

        $address = $this->resolver !== null ? $this->resolver->getIp($request) : $request->getClientIp();
        $ip = IpAddress::publicAddress($address);

        if ($ip === null) {
            // A forwarded request with no public address usually means a proxy
            // setting is wrong, and then no visitor's country is ever known.
            if ($request->headers->has('X-Forwarded-For')) {
                $client->warnNoPublicIp();
            }

            return new IpInfo(error: 'no_public_ip');
        }

        return $client->find($ip);
    }
}
