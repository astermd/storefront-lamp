<?php

declare(strict_types=1);

namespace AsterMD\Storefront\Tests\Payment;

use AsterMD\Storefront\Bootstrap\AppFactory;
use AsterMD\Storefront\Payment\AdapterRegistry;
use AsterMD\Storefront\Payment\PaymentAdapter;
use AsterMD\Storefront\Payment\RefusingTransport;
use AsterMD\Storefront\Support\Config;
use AsterMD\Storefront\Tests\Support\ConfigVariant;
use AsterMD\VrioClient\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * The fence around the payment provider in the test environment.
 *
 * Every EMR port has a Null implementation that the test environment binds, so
 * a test cannot reach the EMR even by accident. Payment has no such port
 * substitution — the adapter is chosen from synced channel data rather than
 * from the environment (`[14.3]`) — so the container hands out a real provider
 * adapter under the suite. What stops a forgotten stub from placing a real
 * order is the transport beneath it, and that is what these assert.
 */
final class RefusingTransportTest extends TestCase
{
    use ConfigVariant;

    /**
     * A channel on a provider that has an adapter, so the fence has something
     * to be asserted against.
     *
     * Placeholders throughout; nothing here reaches a network, which is the
     * whole point of the case.
     */
    /** The same, on the second provider, whose client declares its own transport interface. */
    private const array CHECKOUT_CHAMP_CHANNEL = [
        'channel' => ['id' => 'refusing-transport-test-channel', 'name' => 'Refusing Transport Test'],
        'payment_processor' => [
            'provider_category' => 'checkout_champ',
            'name' => 'Refusing Transport Test Processor',
            'config' => [
                'api_endpoint' => 'https://api.checkoutchamp.com',
                'api_username' => 'not-a-real-login',
                'api_password' => 'not-a-real-password',
            ],
        ],
    ];

    /** The third, whose SDK takes its HTTP client process-wide rather than per client. */
    private const array STRIPE_CHANNEL = [
        'channel' => ['id' => 'refusing-transport-test-channel', 'name' => 'Refusing Transport Test'],
        'payment_processor' => [
            'provider_category' => 'stripe',
            'name' => 'Refusing Transport Test Processor',
            'config' => [
                'api_endpoint' => 'https://api.stripe.com',
                'api_key' => 'sk_test_not-a-real-key',
                'publishable_key' => 'pk_test_not-a-real-key',
            ],
        ],
    ];

    private const array VRIO_CHANNEL = [
        'channel' => ['id' => 'refusing-transport-test-channel', 'name' => 'Refusing Transport Test'],
        'payment_processor' => [
            'provider_category' => 'vrio',
            'name' => 'Refusing Transport Test Processor',
            'config' => [
                'api_endpoint' => 'https://api.vrio.app',
                'api_key' => 'not-a-real-key',
                'campaign_id' => '147',
                'connection_id' => '1',
            ],
        ],
    ];

    /** The fourth, whose client has no vendored package and so declares its own transport interface too. */
    private const array NMI_CHANNEL = [
        'channel' => ['id' => 'refusing-transport-test-channel', 'name' => 'Refusing Transport Test'],
        'payment_processor' => [
            'provider_category' => 'nmi',
            'name' => 'Refusing Transport Test Processor',
            'config' => [
                'api_endpoint' => 'https://sandbox.nmi.com/api',
                'private_api_key' => 'not-a-real-key',
                'public_key' => 'not-a-real-key',
            ],
        ],
    ];

    public function testEveryRegisteredProviderIsFencedAndNotJustTheFirstOne(): void
    {
        // The fence has to be per adapter, because each provider's client
        // declares its own transport interface — so a second provider added
        // without one would be a live wire nothing in the suite would notice
        // until it charged a card.
        //
        // Asserted by resolving each registered category and requiring the
        // innermost transport to refuse, rather than by naming the classes: a
        // third provider registered without a fence fails here.
        $channels = [
            'vrio' => self::VRIO_CHANNEL,
            'checkout_champ' => self::CHECKOUT_CHAMP_CHANNEL,
            'stripe' => self::STRIPE_CHANNEL,
            'nmi' => self::NMI_CHANNEL,
        ];

        // The list above is written by hand, so it is held to the registry: a
        // provider registered without a channel here is one this case never
        // looked at.
        $registered = AppFactory::create(dirname(__DIR__, 2))->getContainer()?->get(AdapterRegistry::class)->categories();
        self::assertEqualsCanonicalizing(array_keys($channels), $registered ?? []);

        foreach ($channels as $category => $channel) {
            $adapter = AppFactory::create(dirname(__DIR__, 2), [
                Config::class => $this->configWith(['channel.generated' => $channel]),
            ])->getContainer()?->get(PaymentAdapter::class);

            self::assertNotNull($adapter);

            $seen = 0;
            while (!property_exists($adapter, 'apiFactory')) {
                $adapter = (new \ReflectionProperty($adapter, 'inner'))->getValue($adapter);
                self::assertIsObject($adapter, $category . ': a decorator chain that does not end in an object');
                self::assertLessThan(10, ++$seen, $category . ': the decorator chain does not terminate');
            }

            $factory = (new \ReflectionProperty($adapter, 'apiFactory'))->getValue($adapter);
            $transport = (new \ReflectionProperty($factory, 'transport'))->getValue($factory);

            self::assertNotNull($transport, $category . ': the test environment left the transport slot empty');

            // The wire log wraps the transport rather than replacing it, so on
            // a machine with that switch on the refusal sits one layer down.
            $seen = 0;
            while (!str_contains($transport::class, 'Refusing') && property_exists($transport, 'inner')) {
                $transport = (new \ReflectionProperty($transport, 'inner'))->getValue($transport);
                self::assertIsObject($transport, $category . ': a transport chain that does not end in an object');
                self::assertLessThan(10, ++$seen, $category . ': the transport chain does not terminate');
            }

            self::assertStringContainsString(
                'Refusing',
                $transport::class,
                $category . ': the test environment did not fence this provider',
            );
        }
    }

    public function testTheTransportRefusesToSend(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Refusing to send/');

        (new RefusingTransport())->send(new Request('POST', 'https://example.test/order', [], ''));
    }

    /**
     * The binding, not the class.
     *
     * Asserting that a refusing transport refuses proves nothing about the
     * application; what matters is that the container actually reaches for one
     * under the test environment. Decorators are peeled by looking for the
     * property rather than by naming a class, so a wrapper added later cannot
     * quietly turn this into an assertion about nothing.
     */
    public function testTheContainerGivesTheTestEnvironmentARefusingTransport(): void
    {
        $root = dirname(__DIR__, 2);

        // The channel is supplied rather than read. What must be proved is that
        // the test environment fences a *resolvable* provider, and which
        // provider the deployment happens to have synced is not this case's
        // subject — a fresh clone has synced none, and a clone synced to a
        // channel whose processor has no adapter resolves the null one. Both
        // would have made this pass by reaching nothing, which is exactly the
        // vacuous assertion the fence exists to avoid.
        $adapter = AppFactory::create($root, [
            Config::class => $this->configWith(['channel.generated' => self::VRIO_CHANNEL]),
        ])->getContainer()?->get(PaymentAdapter::class);

        self::assertNotNull($adapter);

        $seen = 0;
        while (!property_exists($adapter, 'apiFactory')) {
            $adapter = (new \ReflectionProperty($adapter, 'inner'))->getValue($adapter);
            self::assertIsObject($adapter, 'a decorator chain that does not end in an object');
            self::assertLessThan(10, ++$seen, 'the decorator chain does not terminate');
        }

        $factory = (new \ReflectionProperty($adapter, 'apiFactory'))->getValue($adapter);
        $transport = (new \ReflectionProperty($factory, 'transport'))->getValue($factory);

        // The wire log wraps the transport rather than replacing it, so on a
        // machine with that switch on the refusal sits one layer down. What
        // matters is the innermost client — the only one that could reach the
        // provider — so peel to it rather than asserting on the outermost.
        $seen = 0;
        while ($transport !== null && !$transport instanceof RefusingTransport) {
            self::assertTrue(
                property_exists($transport, 'inner'),
                'the provider transport chain ends in something that can reach the network: ' . $transport::class,
            );
            $transport = (new \ReflectionProperty($transport, 'inner'))->getValue($transport);
            self::assertLessThan(10, ++$seen, 'the transport chain does not terminate');
        }

        self::assertInstanceOf(RefusingTransport::class, $transport);
    }
}
