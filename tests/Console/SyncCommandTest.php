<?php

declare(strict_types=1);

namespace AsterMD\Storefront\Tests\Console;

use AsterMD\Storefront\Catalog\CatalogBuilder;
use AsterMD\Storefront\Catalog\CatalogValidator;
use AsterMD\Storefront\Catalog\MediaLocalizer;
use AsterMD\Storefront\Console\SyncCommand;
use AsterMD\Storefront\Emr\ClientFactory;
use AsterMD\Storefront\Support\Config;
use AsterMD\Storefront\Tests\Support\FakeEmrHttpClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class SyncCommandTest extends TestCase
{
    /** The channel id the fixture payload carries, so a case can say whether it is re-syncing or switching. */
    private const string CHANNEL_ID = '6a1c2a565f315cee0e41c395';

    private string $appConfigDir;

    private string $syncConfigDir;

    private string $mediaDir;

    private string $rootDir;

    /** @var array<string, string|null> */
    private array $originalEnv = [];

    protected function setUp(): void
    {
        foreach (['ASTERMD_CLIENT_ID', 'ASTERMD_CLIENT_SECRET'] as $key) {
            $this->originalEnv[$key] = $_ENV[$key] ?? null;
        }
        $_ENV['ASTERMD_CLIENT_ID'] = 'test-client-id';
        $_ENV['ASTERMD_CLIENT_SECRET'] = 'test-client-secret';

        $this->appConfigDir = sys_get_temp_dir() . '/sync-app-config-' . uniqid();
        $this->syncConfigDir = sys_get_temp_dir() . '/sync-config-' . uniqid();
        $this->mediaDir = sys_get_temp_dir() . '/sync-media-' . uniqid();
        $this->rootDir = sys_get_temp_dir() . '/sync-root-' . uniqid();
        mkdir($this->appConfigDir);
        mkdir($this->syncConfigDir);
        mkdir($this->rootDir);
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnv as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $value;
            }
        }

        foreach ([$this->appConfigDir, $this->syncConfigDir, $this->mediaDir] as $dir) {
            self::removeDir($dir);
        }
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (glob($dir . '/*') ?: [] as $file) {
            is_dir($file) ? self::removeDir($file) : @unlink($file);
        }

        @rmdir($dir);
    }

    private function config(?string $channelId = 'channel-123'): Config
    {
        $channelIdExport = $channelId === null ? 'null' : "'" . $channelId . "'";
        file_put_contents(
            $this->appConfigDir . '/app.php',
            "<?php return ['emr' => ['base_host' => 'sales.example.test', 'channel_id' => {$channelIdExport}]];",
        );

        return Config::load($this->appConfigDir);
    }

    /** @return array<string, mixed> the full channel-details fixture envelope (`success`/`data`/...) */
    private function fixtureEnvelope(): array
    {
        return json_decode(
            (string) file_get_contents(dirname(__DIR__) . '/fixtures/channel-details.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }

    /** @return array<string, mixed> the `data` subtree of the channel-details fixture */
    private function fixtureData(): array
    {
        return $this->fixtureEnvelope()['data'];
    }

    private function tokenRoute(): array
    {
        return [200, [
            'success' => true,
            'data' => [
                'access_token' => 'test-token',
                'access_token_expiry' => '2099-01-01T00:00:00.000Z',
            ],
        ]];
    }

    private function fakeClient(): FakeEmrHttpClient
    {
        return new FakeEmrHttpClient([
            '/v1/auth/api-credentials/token' => $this->tokenRoute(),
            '/v1/sales/channels/detail/' => [200, $this->fixtureEnvelope()],
            'products/' => [200, 'FAKE-IMAGE-BYTES'],
        ]);
    }

    public function testDryRunPrintsBothDiffsMediaCountAndProviderWarningAndWritesNothing(): void
    {
        $fake = $this->fakeClient();
        $command = new SyncCommand(new ClientFactory($this->config(), $this->rootDir), $this->syncConfigDir, $this->mediaDir, $fake);
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute([]));

        $display = $tester->getDisplay();
        self::assertStringContainsString('products.generated.php', $display);
        self::assertStringContainsString('channel.generated.php', $display);

        $expectedCatalog = CatalogBuilder::build($this->fixtureData(), 'USD');
        $expectedRemoteImages = 0;
        $expectedMissingProviders = 0;
        foreach ($expectedCatalog['products'] as $product) {
            if (($product['remote_image'] ?? null) !== null) {
                $expectedRemoteImages++;
            }
            foreach ($product['variants'] as $variant) {
                if (($variant['provider'] ?? null) === null) {
                    $expectedMissingProviders++;
                }
            }
        }

        self::assertStringContainsString(sprintf('media: %d images would be localised', $expectedRemoteImages), $display);
        self::assertStringContainsString(sprintf('%d variants lack provider identifiers', $expectedMissingProviders), $display);

        self::assertFileDoesNotExist($this->syncConfigDir . '/products.generated.php');
        self::assertFileDoesNotExist($this->syncConfigDir . '/channel.generated.php');
        self::assertDirectoryDoesNotExist($this->mediaDir);
    }

    public function testApplyWritesBothFilesAndProductsFileRoundTripsToLocalizedBuilderOutput(): void
    {
        $fake = $this->fakeClient();
        $command = new SyncCommand(new ClientFactory($this->config(), $this->rootDir), $this->syncConfigDir, $this->mediaDir, $fake);
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute(['--apply' => true]));

        $display = $tester->getDisplay();
        $expectedMissingProviders = 0;
        foreach (CatalogBuilder::build($this->fixtureData(), 'USD')['products'] as $product) {
            foreach ($product['variants'] as $variant) {
                if (($variant['provider'] ?? null) === null) {
                    $expectedMissingProviders++;
                }
            }
        }
        self::assertStringContainsString(sprintf('%d variants lack provider identifiers', $expectedMissingProviders), $display);

        $productsFile = $this->syncConfigDir . '/products.generated.php';
        $channelFile = $this->syncConfigDir . '/channel.generated.php';
        self::assertFileExists($productsFile);
        self::assertFileExists($channelFile);

        // Independently localize the same builder output against a separate media dir
        // (same fake transport => identical content-hashed filenames) to get the
        // expected written catalog without depending on the command's own side effects.
        $expectedMediaDir = sys_get_temp_dir() . '/sync-media-expected-' . uniqid();
        $expectedLocalizer = new MediaLocalizer($this->fakeClient(), $expectedMediaDir, 'https://cdn.astermd.com');
        $expected = $expectedLocalizer->localize(CatalogBuilder::build($this->fixtureData(), 'USD'))['catalog'];

        /** @var array<string, mixed> $actual */
        $actual = require $productsFile;
        self::assertSame($expected, $actual);
        self::removeDir($expectedMediaDir);

        /** @var array<string, mixed> $channel */
        $channel = require $channelFile;
        self::assertSame('vrio', $channel['payment_processor']['provider_category']);
        self::assertSame('6a1c2a565f315cee0e41c395', $channel['channel']['id']);
    }

    public function testApplyRequestsImagesUnderTheAssetEnvironmentSegment(): void
    {
        $fake = $this->fakeClient();
        $command = new SyncCommand(new ClientFactory($this->config(), $this->rootDir), $this->syncConfigDir, $this->mediaDir, $fake);
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute(['--apply' => true]));

        self::assertNotEmpty($fake->requests);
        foreach ($fake->requests as $request) {
            $path = (string) $request->getUri()->getPath();
            if (str_contains($path, 'products/')) {
                self::assertStringContainsString('/ui/production/', $path);
            }
        }
    }

    public function testAHandAddedKeyOutsideTheProcessorBlockSurvivesARepeatSync(): void
    {
        // Merge-keep-extra still applies to the file as a whole, so an
        // operator's own key survives a re-sync of the same channel.
        file_put_contents(
            $this->syncConfigDir . '/channel.generated.php',
            '<?php return ' . var_export([
                'channel' => ['id' => self::CHANNEL_ID, 'name' => 'Whatever Was Here Before'],
                'operator_notes' => ['owner' => 'ops@example.test'],
                'payment_processor' => ['provider_category' => 'vrio', 'name' => 'Previous', 'config' => []],
            ], true) . ';',
        );

        $fake = $this->fakeClient();
        $command = new SyncCommand(new ClientFactory($this->config(), $this->rootDir), $this->syncConfigDir, $this->mediaDir, $fake);
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute(['--apply' => true]));

        /** @var array<string, mixed> $channel */
        $channel = require $this->syncConfigDir . '/channel.generated.php';

        self::assertSame('ops@example.test', $channel['operator_notes']['owner']);
        self::assertSame('vrio', $channel['payment_processor']['provider_category']);
        self::assertSame('REDACTED', $channel['payment_processor']['config']['api_key']);
    }

    public function testTheProcessorBlockIsReplacedRatherThanMergedOnEverySync(): void
    {
        // The block is generated end to end — every key in it is one provider's
        // own vocabulary — and nothing in this codebase reads a hand-added key
        // from it. Merging could therefore only ever keep a key the configured
        // provider has no use for, or a credential belonging to one this
        // deployment no longer talks to. This is also what heals a file that was
        // already polluted before the rule existed: a plain re-sync cleans it.
        $this->writeExistingChannel(self::CHANNEL_ID, 'vrio', [
            'api_key' => 'a-previous-live-jwt',
            'pharmacy' => 'pharmacy_hub',
            'dashboard_url' => 'https://example.test',
            'debug_log' => true,
        ]);

        $fake = $this->fakeClient();
        $command = new SyncCommand(new ClientFactory($this->config(), $this->rootDir), $this->syncConfigDir, $this->mediaDir, $fake);
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute(['--apply' => true]));

        /** @var array<string, mixed> $channel */
        $channel = require $this->syncConfigDir . '/channel.generated.php';
        $config = $channel['payment_processor']['config'];

        self::assertSame('REDACTED', $config['api_key'], 'the payload\'s own key, not the one on disk');
        self::assertArrayNotHasKey('pharmacy', $config);
        self::assertArrayNotHasKey('dashboard_url', $config);
        self::assertArrayNotHasKey('debug_log', $config);
    }

    public function testPointingAtADifferentChannelKeepsNothingFromTheOldOne(): void
    {
        // Switching `.env` to a channel on a different processor left the
        // previous channel's live `api_key` in the file, beside the new
        // provider's own username and password — two providers' credentials in
        // one gitignored-because-it-holds-credentials file, plus routing hints
        // meaning nothing to the provider now configured.
        //
        // The merge cannot tell an operator's hand-addition from the previous
        // provider's own key, so identity decides instead: a different channel
        // is a different deployment target and nothing in the file survives.
        $this->writeExistingChannel('a-different-channel', 'vrio', [
            'api_key' => 'previous-channel-live-jwt',
            'campaign_id' => 'previous-channel-campaign',
            'debug_log' => true,
        ]);

        $fake = $this->fakeClient();
        $command = new SyncCommand(new ClientFactory($this->config(), $this->rootDir), $this->syncConfigDir, $this->mediaDir, $fake);
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute(['--apply' => true]));

        /** @var array<string, mixed> $channel */
        $channel = require $this->syncConfigDir . '/channel.generated.php';
        $config = $channel['payment_processor']['config'];

        self::assertSame(self::CHANNEL_ID, $channel['channel']['id']);
        self::assertSame('REDACTED', $config['api_key'], 'the new channel\'s own key, not the old one');
        self::assertNotSame('previous-channel-campaign', $config['campaign_id'] ?? null, 'no routing hint outlives its channel');
        self::assertArrayNotHasKey('debug_log', $config, 'a hand-added key does not outlive the channel it was added for');
    }

    public function testChangingProviderOnOneChannelReplacesTheProcessorBlockOnly(): void
    {
        // The narrower case: same channel, its payment processor swapped. The
        // channel stanza is still describing the same thing, so it merges — but
        // the processor block belongs to a provider that is no longer
        // configured, and every key in it is that provider's vocabulary.
        $this->writeExistingChannel(self::CHANNEL_ID, 'checkout_champ', [
            'api_username' => 'store_api',
            'api_password' => 'a-live-password',
        ]);

        $fake = $this->fakeClient();
        $command = new SyncCommand(new ClientFactory($this->config(), $this->rootDir), $this->syncConfigDir, $this->mediaDir, $fake);
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute(['--apply' => true]));

        /** @var array<string, mixed> $channel */
        $channel = require $this->syncConfigDir . '/channel.generated.php';

        self::assertSame('vrio', $channel['payment_processor']['provider_category']);
        self::assertArrayNotHasKey('api_username', $channel['payment_processor']['config']);
        self::assertArrayNotHasKey('api_password', $channel['payment_processor']['config']);
    }

    /** @param array<string, mixed> $config */
    private function writeExistingChannel(string $channelId, string $providerCategory, array $config): void
    {
        file_put_contents(
            $this->syncConfigDir . '/channel.generated.php',
            '<?php return ' . var_export([
                'channel' => ['id' => $channelId, 'name' => 'Whatever Was Here Before'],
                'payment_processor' => [
                    'provider_category' => $providerCategory,
                    'name' => 'Previous',
                    'config' => $config,
                ],
            ], true) . ';',
        );
    }

    public function testMissingChannelIdExitsOne(): void
    {
        $command = new SyncCommand(
            new ClientFactory($this->config(null), $this->rootDir),
            $this->syncConfigDir,
            $this->mediaDir,
            new FakeEmrHttpClient([]),
        );
        $tester = new CommandTester($command);

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('no channel id', $tester->getDisplay());
    }

    public function testValidatorErrorCausesApplyToExitTwo(): void
    {
        $fake = $this->fakeClient();
        $validator = static fn (array $catalog): array => ['errors' => ['boom'], 'warnings' => []];
        $command = new SyncCommand(
            new ClientFactory($this->config(), $this->rootDir),
            $this->syncConfigDir,
            $this->mediaDir,
            $fake,
            $validator,
        );
        $tester = new CommandTester($command);

        self::assertSame(2, $tester->execute(['--apply' => true]));
        self::assertStringContainsString('validation error: boom', $tester->getDisplay());
        self::assertFileExists($this->syncConfigDir . '/products.generated.php');
    }

    /**
     * Proves the bin/console-style wiring (`fn (array $catalog): array => (new
     * CatalogValidator())->validate($catalog)`) actually runs the real
     * validator during `--apply` — closing the "validation: skipped" gap. The
     * fixture-built catalog is structurally valid (see CatalogValidatorTest),
     * so apply exits 0 and prints neither a "validation error" nor the
     * "validator not wired" skip message.
     */
    public function testRealValidatorWiredBinConsoleStyleRunsDuringApplyAndExitsZero(): void
    {
        $fake = $this->fakeClient();
        $validator = static fn (array $catalog): array => (new CatalogValidator())->validate($catalog);
        $command = new SyncCommand(
            new ClientFactory($this->config(), $this->rootDir),
            $this->syncConfigDir,
            $this->mediaDir,
            $fake,
            $validator,
        );
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute(['--apply' => true]));

        $display = $tester->getDisplay();
        self::assertStringNotContainsString('validation: skipped', $display);
        self::assertStringNotContainsString('validation error:', $display);
    }

    public function testValidatorSeamSkippedMessageWhenNoneWired(): void
    {
        $fake = $this->fakeClient();
        $command = new SyncCommand(new ClientFactory($this->config(), $this->rootDir), $this->syncConfigDir, $this->mediaDir, $fake);
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute(['--apply' => true]));
        self::assertStringContainsString('validation: skipped (validator not wired)', $tester->getDisplay());
    }

    /**
     * The channel's assigned subscriptions come with its details, and on a
     * channel whose orders can name a plan the variant a plan sells is sold on
     * that plan at its first payment. On any other the same data sells
     * everything one-off.
     */
    public function testAChannelWhoseOrdersCanNameAPlanSellsItsAssignedPlans(): void
    {
        $variantId = '6a1c28245f315cee0e41c344';

        foreach (['stripe', 'nmi', 'vrio', 'checkout_champ'] as $provider) {
            self::assertSame(['6adf4668a103373c607b85a1', 9900, 4900], $this->syncedPlanOn($provider, $variantId), $provider);
        }

        self::assertNull($this->syncedPlanOn('some_other_provider', $variantId));
    }

    /**
     * A variant several plans sell is put on every one of them, each saying
     * whether checkout holds its first payment or takes it -- the plan's
     * first charge's `payment_mode`, which nothing else carries to checkout.
     */
    public function testEveryPlanSellingAVariantIsSyncedWithHowItsFirstPaymentSettles(): void
    {
        $variantId = '6a1c28245f315cee0e41c344';
        $held = [
            'plan_id' => '6adf4668a103373c607b85a2',
            'plan' => [
                '_id' => '6adf4668a103373c607b85a2',
                'name' => 'tadalafil-quarterly',
                'display_name' => 'Tadalafil — every 3 months',
                'description' => 'Held until your doctor approves',
                'product_id' => '6a1c28245f315cee0e41c346',
                'steps' => [
                    [
                        'step_id' => 's1',
                        'type' => 'shipment',
                        'schedule' => ['start_day' => 0, 'recurrence' => 'ongoing', 'interval_days' => 90, 'occurrence_count' => 1],
                        'items_by_cycle' => [['items' => [[
                            'product_id' => '6a1c28245f315cee0e41c346',
                            'variant_id' => $variantId,
                            'price_cents' => 27000,
                            'quantity' => 1,
                        ]]]],
                    ],
                    [
                        'step_id' => 'hold',
                        'type' => 'charge',
                        'schedule' => ['start_day' => 0, 'recurrence' => 'once', 'interval_days' => 0, 'occurrence_count' => 1],
                        'payment_mode' => 'pre_auth',
                        'amount_source' => 'fixed',
                        'amount_cents' => 27000,
                    ],
                ],
            ],
        ];

        $variant = $this->syncedVariant('stripe', $variantId, [$held]);

        self::assertSame('6adf4668a103373c607b85a1', $variant['plan']['id'] ?? null, 'the lower id is still the default');
        self::assertSame(9900, $variant['price_cents']);
        self::assertSame(['6adf4668a103373c607b85a1', '6adf4668a103373c607b85a2'], array_column($variant['plans'] ?? [], 'id'));
        self::assertSame(['capture', 'authorize'], array_column($variant['plans'] ?? [], 'settlement'));
        self::assertSame('Held until your doctor approves', $variant['plans'][1]['description'] ?? null);
        self::assertSame(27000, $variant['plans'][1]['first_payment_cents'] ?? null);
    }

    /** @return array{0: string, 1: int, 2: mixed}|null the plan id, the variant's price and its list price */
    private function syncedPlanOn(string $providerCategory, string $variantId): ?array
    {
        $variant = $this->syncedVariant($providerCategory, $variantId);

        return isset($variant['plan'])
            ? [$variant['plan']['id'], $variant['price_cents'], $variant['list_price_cents']]
            : null;
    }

    /**
     * Syncs the fixture channel with a monthly plan selling the variant, plus
     * any further subscriptions, and returns the variant as it was written.
     *
     * @param list<array<string, mixed>> $moreSubscriptions
     * @return array<string, mixed>
     */
    private function syncedVariant(string $providerCategory, string $variantId, array $moreSubscriptions = []): array
    {
        $envelope = $this->fixtureEnvelope();
        $envelope['data']['payment_processor']['provider_category'] = $providerCategory;
        $envelope['data']['subscriptions'] = [[
            'plan_id' => '6adf4668a103373c607b85a1',
            'plan' => [
                '_id' => '6adf4668a103373c607b85a1',
                'name' => 'tadalafil-monthly',
                'display_name' => 'Tadalafil — monthly',
                'product_id' => '6a1c28245f315cee0e41c346',
                'steps' => [
                    [
                        'step_id' => 's1',
                        'type' => 'shipment',
                        'schedule' => ['start_day' => 0, 'recurrence' => 'ongoing', 'interval_days' => 30, 'occurrence_count' => 1],
                        'items_by_cycle' => [['items' => [[
                            'product_id' => '6a1c28245f315cee0e41c346',
                            'variant_id' => $variantId,
                            'price_cents' => 9900,
                            'quantity' => 1,
                        ]]]],
                    ],
                    [
                        'step_id' => 'c1',
                        'type' => 'charge',
                        'schedule' => ['start_day' => 0, 'recurrence' => 'ongoing', 'interval_days' => 30, 'occurrence_count' => 1],
                        'amount_source' => 'from_products',
                        'pays_for_step_ids' => ['s1'],
                    ],
                ],
            ],
        ], ...$moreSubscriptions];

        $fake = new FakeEmrHttpClient([
            '/v1/auth/api-credentials/token' => $this->tokenRoute(),
            '/v1/sales/channels/detail/' => [200, $envelope],
            'products/' => [200, 'FAKE-IMAGE-BYTES'],
        ]);
        $command = new SyncCommand(new ClientFactory($this->config(), $this->rootDir), $this->syncConfigDir, $this->mediaDir, $fake);
        self::assertSame(0, (new CommandTester($command))->execute(['--apply' => true]));

        /** @var array<string, mixed> $catalog */
        $catalog = require $this->syncConfigDir . '/products.generated.php';
        foreach ($catalog['products'] as $product) {
            foreach ($product['variants'] as $variant) {
                if ((string) $variant['id'] === $variantId) {
                    return $variant;
                }
            }
        }

        self::fail('The synced catalog has no variant ' . $variantId);
    }
}
