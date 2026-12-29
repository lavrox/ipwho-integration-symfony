<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Tests;

use InvalidArgumentException;
use Ipwho\Symfony\Attribute\AllowCountries;
use Ipwho\Symfony\Attribute\BlockCountries;
use Ipwho\Symfony\Event\CountryRefusedEvent;
use Ipwho\Symfony\Tests\App\FakeApi;
use Ipwho\Symfony\Tests\App\TestListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;

class CountryRulesTest extends TestCase
{
    private function statusOf(string $path, ?string $ip = '91.0.0.1'): int
    {
        return $this->visit($ip, $path)->getStatusCode();
    }

    public function test_block_refuses_a_listed_country_and_lets_others_through(): void
    {
        $blocked = $this->visit('91.0.0.1', '/blocked');

        $this->assertSame(403, $blocked->getStatusCode());
        $this->assertStringContainsString('no-store', (string) $blocked->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $blocked->headers->get('Cache-Control'));
        $this->assertSame(451, $this->statusOf('/legal'));
        $this->assertSame(200, $this->statusOf('/other'));
    }

    public function test_allow_lets_through_only_the_listed_countries(): void
    {
        $this->assertSame(200, $this->statusOf('/eu'));
        $this->assertSame(403, $this->statusOf('/au'));
    }

    public function test_an_unknown_country_is_let_through_unless_unknown_is_block(): void
    {
        FakeApi::$reply = fn () => FakeApi::json(500, []);

        $this->assertSame(200, $this->statusOf('/lenient'));
        $this->assertSame(403, $this->statusOf('/strict'));

        $this->boot(['unknown_country' => 'block']);
        $this->assertSame(403, $this->statusOf('/other'));
    }

    public function test_a_rule_holds_for_every_way_of_reaching_the_controller(): void
    {
        foreach (['/blocked', '/blocked?x=1', '/%62locked', '/report', '/report.json', '/report.xml', '/forwarding', '/shop'] as $path) {
            $this->assertSame(403, $this->statusOf($path), $path);
        }

        foreach (['/blocked/', '/BLOCKED'] as $path) {
            $this->assertNotSame(200, $this->statusOf($path), $path);
        }

        $this->assertSame(403, $this->visit('91.0.0.1', '/blocked', 'HEAD')->getStatusCode());
    }

    public function test_a_rule_on_a_parent_class_holds(): void
    {
        $this->assertSame(403, $this->statusOf('/account'));
    }

    public function test_a_rule_holds_when_something_answers_before_the_controller(): void
    {
        // The security firewall answers a login POST here, at priority 8.
        TestListener::$onRequest = fn (RequestEvent $event) => $event->setResponse(new Response('signed in'));

        // A rule on a method, on a parent class and on an invokable controller.
        foreach (['/blocked', '/account', '/shop'] as $path) {
            $this->assertSame(403, $this->visit('91.0.0.1', $path, 'POST')->getStatusCode(), $path);
        }

        foreach (['/eu', '/health'] as $path) {
            $this->assertSame('signed in', $this->visit('91.0.0.1', $path, 'POST')->getContent(), $path);
        }
    }

    public function test_a_custom_refusal(): void
    {
        TestListener::$onRefusal = fn (CountryRefusedEvent $event) => $event->setResponse(
            new RedirectResponse('/sorry?from='.$event->getVisitor()->countryCode),
        );

        $response = $this->visit('91.0.0.1', '/blocked');

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/sorry?from=DE', $response->headers->get('Location'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_a_refusal_listener_that_sets_nothing_still_refuses(): void
    {
        $ran = 0;
        TestListener::$onRefusal = function () use (&$ran): void {
            $ran++;
        };

        $this->assertSame(403, $this->statusOf('/blocked'));
        $this->assertSame(1, $ran);
    }

    public function test_an_app_wide_block(): void
    {
        $this->boot(['block_countries' => ['de']]);

        $this->assertSame(403, $this->statusOf('/'));
        $this->assertSame(403, $this->statusOf('/au'));
        $this->assertCount(1, FakeApi::$calls);
    }

    public function test_an_app_wide_allow_list(): void
    {
        $this->boot(['allow_countries' => ['AU'], 'refusal_status' => 451]);
        $this->assertSame(451, $this->statusOf('/'));

        $this->boot(['allow_countries' => ['DE']]);
        $this->assertSame(200, $this->statusOf('/'));
    }

    public function test_mistakes_in_a_rule_are_errors(): void
    {
        $this->assertSame(500, $this->statusOf('/bad-code'));
        $this->assertInstanceOf(InvalidArgumentException::class, $this->thrown()[0] ?? null);

        $mistakes = [
            new BlockCountries(['Germany']),
            new BlockCountries(['EU']),
            new AllowCountries([]),
            new BlockCountries(['DE'], unknown: 'deny'),
            new BlockCountries(['DE'], status: 200),
        ];

        foreach ($mistakes as $index => $mistake) {
            try {
                $mistake->refuses(null, 'allow');
                $this->fail("mistake {$index} was accepted");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
