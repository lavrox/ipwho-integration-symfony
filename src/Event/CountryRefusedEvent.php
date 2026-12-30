<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Event;

use Ipwho\Symfony\IpInfo;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * A country rule is refusing a visitor. Set your own response if you like. The
 * visitor is refused whether you do or not.
 */
final class CountryRefusedEvent extends Event
{
    public function __construct(
        private readonly Request $request,
        private readonly IpInfo $visitor,
        private Response $response,
    ) {}

    public function getRequest(): Request
    {
        return $this->request;
    }

    public function getVisitor(): IpInfo
    {
        return $this->visitor;
    }

    public function getResponse(): Response
    {
        return $this->response;
    }

    public function setResponse(Response $response): void
    {
        $this->response = $response;
    }
}
