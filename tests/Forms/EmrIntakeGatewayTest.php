<?php

declare(strict_types=1);

namespace AsterMD\Storefront\Tests\Forms;

use AsterMD\Sdk\Enum\Event;
use AsterMD\Storefront\Emr\ClientFactory;
use AsterMD\Storefront\Forms\EmrIntakeGateway;
use AsterMD\Storefront\Support\Config;
use AsterMD\Storefront\Support\OperatorLog;
use AsterMD\Storefront\Tests\Support\FakeEmrHttpClient;
use PHPUnit\Framework\TestCase;

final class EmrIntakeGatewayTest extends TestCase
{
    private const TOKEN_ROUTE = ['/v1/auth/api-credentials/token' => [200, [
        'success' => true,
        'data' => ['access_token' => 'test-token', 'access_token_expiry' => '2099-01-01T00:00:00.000Z'],
    ]]];

    private string $dir;
    private string $rootDir;
    private string $logFile;

    /** @var array<string, string|null> */
    private array $originalEnv = [];

    protected function setUp(): void
    {
        foreach (['ASTERMD_CLIENT_ID', 'ASTERMD_CLIENT_SECRET'] as $key) {
            $this->originalEnv[$key] = $_ENV[$key] ?? null;
        }
        $_ENV['ASTERMD_CLIENT_ID'] = 'test-client-id';
        $_ENV['ASTERMD_CLIENT_SECRET'] = 'test-client-secret';

        $this->dir = sys_get_temp_dir() . '/emr-intake-gateway-' . uniqid();
        mkdir($this->dir);
        $this->rootDir = sys_get_temp_dir() . '/emr-intake-gateway-root-' . uniqid();
        mkdir($this->rootDir);
        $this->logFile = sys_get_temp_dir() . '/emr-intake-gateway-log-' . uniqid() . '.log';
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

        if (is_file($this->logFile)) {
            unlink($this->logFile);
        }
    }

    private function clientFactory(): ClientFactory
    {
        file_put_contents(
            $this->dir . '/app.php',
            '<?php return ["emr" => ["base_host" => "sales.example.test", "channel_id" => "channel-123"]];',
        );

        return new ClientFactory(Config::load($this->dir), $this->rootDir);
    }

    /** @return list<array{id: string, name: string, label: string, type: string, value: list<array<string, mixed>>}> */
    private function data(): array
    {
        return [[
            'id' => 'f-1',
            'name' => 'weight_loss_history',
            'label' => 'Have you taken a GLP-1 before?',
            'type' => 'radio',
            'value' => [['value' => 'yes', 'label' => 'Yes']],
        ]];
    }

    /** The one request that actually carried the submission, past the token call. */
    private function submissionRequest(FakeEmrHttpClient $http): \Psr\Http\Message\RequestInterface
    {
        $matches = array_values(array_filter(
            $http->requests,
            static fn ($request): bool => str_contains($request->getUri()->getPath(), '/intake-submissions/'),
        ));

        self::assertCount(1, $matches, 'exactly one submission call per record()');

        return $matches[0];
    }

    /**
     * The SDK's own docblock ties the event to the call: an `*Initiated` event
     * is what brings the server-side record into existence, so it must POST to
     * create rather than update a record that does not exist yet.
     */
    public function testAnInitiatedEventCreatesTheSubmission(): void
    {
        $http = new FakeEmrHttpClient(self::TOKEN_ROUTE + [
            '/intake-submissions/create' => [200, ['success' => true, 'data' => ['_id' => 'sub-1']]],
        ]);
        $gateway = new EmrIntakeGateway($this->clientFactory(), new OperatorLog($this->logFile), $http);

        $recorded = $gateway->record('sess-1', Event::IntakeInitiated, 'tf-1', $this->data(), ['page' => 1, 'total' => 5]);

        self::assertTrue($recorded);
        $request = $this->submissionRequest($http);
        self::assertSame('POST', $request->getMethod());
        self::assertStringContainsString('/intake-submissions/create', $request->getUri()->getPath());
    }

    public function testAnInProgressEventUpdatesTheSubmissionForThatSession(): void
    {
        $http = new FakeEmrHttpClient(self::TOKEN_ROUTE + [
            '/intake-submissions/update' => [200, ['success' => true, 'data' => ['_id' => 'sub-1']]],
        ]);
        $gateway = new EmrIntakeGateway($this->clientFactory(), new OperatorLog($this->logFile), $http);

        $recorded = $gateway->record('sess-1', Event::IntakeInProgress, 'tf-1', $this->data(), ['page' => 2, 'total' => 5]);

        self::assertTrue($recorded);
        $request = $this->submissionRequest($http);
        self::assertSame('PUT', $request->getMethod());
        self::assertStringContainsString('/intake-submissions/update/sess-1', $request->getUri()->getPath());
    }

    /**
     * A failed save degrades silently (`[20.2]`) and must never trap someone in
     * a form (`[10.26]`), so the failure reaches the operator log and nothing
     * else. What it may not carry is the provider's own message: the SDK builds
     * it from the response envelope's `message` field, this payload is clinical
     * answers, and key-based redaction cannot see inside a string (`[20.6]`).
     * The exception class and the status have to be enough.
     */
    public function testATransportFailureReportsFalseAndLogsWithoutTheProvidersMessage(): void
    {
        $http = new FakeEmrHttpClient(self::TOKEN_ROUTE + [
            '/intake-submissions/create' => [503, [
                'success' => false,
                'message' => 'Rejected answer "yes" to Have you taken a GLP-1 before?',
            ]],
        ]);
        $gateway = new EmrIntakeGateway($this->clientFactory(), new OperatorLog($this->logFile), $http);

        $recorded = $gateway->record('sess-1', Event::IntakeInitiated, 'tf-1', $this->data(), null);

        self::assertFalse($recorded);
        $log = (string) file_get_contents($this->logFile);
        self::assertStringContainsString('intake.submission_failed', $log);
        self::assertStringContainsString('ApiException', $log);
        self::assertStringContainsString('"status":503', $log);
        self::assertStringNotContainsString('GLP-1', $log);
        self::assertStringNotContainsString('Rejected answer', $log);
    }

    /**
     * The EMR keeps one submission per session and form, so an update is a
     * 404 for a form this session never created (a form replaced on re-sync,
     * a second product's intake). The answers must still land: the gateway
     * creates the record with the step's initiated event, as the SDK requires,
     * then sends the update it was asked for.
     */
    public function testAnUpdateForAFormWithNoRecordCreatesItThenSendsTheUpdate(): void
    {
        $http = new FakeEmrHttpClient(self::TOKEN_ROUTE + [
            '/intake-submissions/update' => [
                [404, ['success' => false, 'message' => 'The requested resource was not found.']],
                [200, ['success' => true, 'data' => ['_id' => 'sub-2']]],
            ],
            '/intake-submissions/create' => [200, ['success' => true, 'data' => ['_id' => 'sub-2']]],
        ]);
        $gateway = new EmrIntakeGateway($this->clientFactory(), new OperatorLog($this->logFile), $http);

        $recorded = $gateway->record('sess-1', Event::IntakeCompleted, 'tf-2', $this->data(), ['page' => 6, 'total' => 6]);

        self::assertTrue($recorded);
        $calls = $this->submissionRequests($http);
        self::assertSame(
            ['PUT /intake-submissions/update', 'POST /intake-submissions/create', 'PUT /intake-submissions/update'],
            array_map(static fn (array $call): string => $call['call'], $calls),
        );
        self::assertSame('intake_initiated', $calls[1]['body']['event'] ?? null, 'a create carries the initiated event');
        self::assertSame('tf-2', $calls[1]['body']['teleform_id'] ?? null);
        self::assertSame(['page' => 6, 'total' => 6], $calls[1]['body']['progress'] ?? null);
        self::assertSame('intake_completed', $calls[2]['body']['event'] ?? null, 'the update still says where the visitor is');
        $log = (string) file_get_contents($this->logFile);
        self::assertStringContainsString('intake.submission_created_on_update', $log);
        self::assertStringNotContainsString('intake.submission_failed', $log);
    }

    public function testAPreQualificationUpdateWithNoRecordCreatesWithItsOwnInitiatedEvent(): void
    {
        $http = new FakeEmrHttpClient(self::TOKEN_ROUTE + [
            '/intake-submissions/update' => [
                [404, ['success' => false, 'message' => 'The requested resource was not found.']],
                [200, ['success' => true, 'data' => ['_id' => 'sub-3']]],
            ],
            '/intake-submissions/create' => [200, ['success' => true, 'data' => ['_id' => 'sub-3']]],
        ]);
        $gateway = new EmrIntakeGateway($this->clientFactory(), new OperatorLog($this->logFile), $http);

        self::assertTrue($gateway->record('sess-1', Event::PreQualifyingInProgress, 'tf-pq', $this->data(), null));

        self::assertSame('pre_qualifying_initiated', $this->submissionRequests($http)[1]['body']['event'] ?? null);
    }

    public function testACreateThatFailsAfterTheNotFoundReportsFalseAndNamesTheCreate(): void
    {
        $http = new FakeEmrHttpClient(self::TOKEN_ROUTE + [
            '/intake-submissions/update' => [404, ['success' => false, 'message' => 'The requested resource was not found.']],
            '/intake-submissions/create' => [503, ['success' => false, 'message' => 'Service unavailable']],
        ]);
        $gateway = new EmrIntakeGateway($this->clientFactory(), new OperatorLog($this->logFile), $http);

        self::assertFalse($gateway->record('sess-1', Event::IntakeInProgress, 'tf-2', $this->data(), null));

        self::assertCount(2, $this->submissionRequests($http), 'no second update after the create failed');
        $log = (string) file_get_contents($this->logFile);
        self::assertStringContainsString('intake.submission_failed', $log);
        self::assertStringContainsString('"operation":"create"', $log);
        self::assertStringNotContainsString('intake.submission_created_on_update', $log);
    }

    /** Only a 404 means "no record yet"; any other failed update is not retried as a create. */
    public function testAnUpdateThatFailsForAnyOtherReasonCreatesNothing(): void
    {
        $http = new FakeEmrHttpClient(self::TOKEN_ROUTE + [
            '/intake-submissions/update' => [503, ['success' => false, 'message' => 'Service unavailable']],
            '/intake-submissions/create' => [200, ['success' => true, 'data' => ['_id' => 'sub-4']]],
        ]);
        $gateway = new EmrIntakeGateway($this->clientFactory(), new OperatorLog($this->logFile), $http);

        self::assertFalse($gateway->record('sess-1', Event::IntakeInProgress, 'tf-1', $this->data(), null));

        self::assertSame(['PUT /intake-submissions/update'], array_column($this->submissionRequests($http), 'call'));
        self::assertStringContainsString('"operation":"update"', (string) file_get_contents($this->logFile));
    }

    /**
     * Every submission call in the order it was sent, past the token call.
     *
     * @return list<array{call: string, body: array<string, mixed>}>
     */
    private function submissionRequests(FakeEmrHttpClient $http): array
    {
        $calls = [];
        foreach ($http->requests as $request) {
            $path = $request->getUri()->getPath();
            if (!str_contains($path, '/intake-submissions/')) {
                continue;
            }
            $body = json_decode((string) $request->getBody(), true);
            $calls[] = [
                'call' => $request->getMethod() . ' ' . (str_contains($path, '/create') ? '/intake-submissions/create' : '/intake-submissions/update'),
                'body' => is_array($body) ? $body : [],
            ];
        }

        return $calls;
    }
}
