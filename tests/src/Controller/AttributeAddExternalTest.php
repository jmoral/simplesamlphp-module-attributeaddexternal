<?php

declare(strict_types=1);

namespace SimpleSAML\Test\attributeaddexternal\Auth\Process;

use PHPUnit\Framework\TestCase;
use SimpleSAML\Error;
use SimpleSAML\Module\attributeaddexternal\Auth\Process\AttributeAddExternal;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Set of tests for "attributeaddexternal" module.
 *
 * These tests never hit the network: AttributeAddExternal::getHttpClient() is overridden
 * with a Symfony MockHttpClient that fakes the responses a real external API would give.
 *
 * @package SimpleSAML\Test
 */
class AttributeAddExternalTest extends TestCase
{
    private string $url = 'https://fakerapi.it/api/v1/users?_quantity=1&_seed=1&_locale=es_ES';

    private string $wrongUrl = 'https://127.0.0.1:8080/wrong';

    private string $serverErrorUrl = 'https://127.0.0.1:8080/server-error';

    /**
     * Options (headers included) of the last request sent through the mock client.
     * @var array<string, mixed>
     */
    private array $lastRequestOptions = [];


    /**
     * Build a mock HTTP client that fakes external responses instead of hitting the network.
     *
     * - the configured wrong URL simulates a connection failure.
     * - the configured server error URL answers with HTTP 500.
     * - google.es simulates a non-JSON response.
     * - anything else (fakerapi.it URLs) returns a canned JSON payload with a
     *   'data.0.username' of 'zpineiro', matching what the real API used to return.
     *
     * The filter's 'context' is applied as client options, as createHttpClient() does.
     * @param array $context
     */
    private function createMockHttpClient(array $context): HttpClientInterface
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->lastRequestOptions = $options;
            if (str_starts_with($url, $this->wrongUrl)) {
                return new MockResponse('', ['error' => "Could not connect to '$url'"]);
            }
            if (str_starts_with($url, $this->serverErrorUrl)) {
                return new MockResponse('internal error', ['http_code' => 500]);
            }
            if (str_contains($url, 'google.es')) {
                return new MockResponse('<html><body>not json</body></html>');
            }
            return new MockResponse((string) json_encode([
                'status' => 'OK',
                'code' => 200,
                'total' => 1,
                'data' => [
                    ['id' => 1, 'username' => 'zpineiro'],
                ],
            ]));
        });
        return $client->withOptions($context);
    }


    /**
     * Helper function to run the filter with a given configuration.
     *
     * @param array $config  The filter configuration.
     * @param array $request  The request state.
     * @return array  The state array after processing.
     */
    private function processFilter(array $config, array $request): array
    {
        $factory = $this->createMockHttpClient(...);
        $filter = new class ($config, null, $factory) extends AttributeAddExternal {
            public function __construct(array &$config, mixed $reserved, private readonly \Closure $clientFactory)
            {
                parent::__construct($config, $reserved);
            }


            #[\Override]
            protected function getHttpClient(array $context): HttpClientInterface
            {
                return ($this->clientFactory)($context);
            }
        };
        $filter->process($request);
        return $request;
    }


    /**
     * Test no new external attribute is added.
     */
    public function testNoExternalAttribute(): void
    {
        $config = [];
        $initialState = [
            'Attributes' => [],
        ];
        $state = $initialState;
        $this->processFilter($config, $state);
        self::assertEquals($initialState, $state);
    }


    /**
     * Test .
     */
    public function testReplace(): void
    {
        $config = [
            'test' => [
                'url' => $this->url,
                'jsonpath' => 'data.0.username',
                'replace' => true,
            ],
        ];
        $initialState = [
            'Attributes' => [
                'test' => 'a',
            ],
        ];
        $result = $this->processFilter($config, $initialState);
        self::assertArrayHasKey("test", $result['Attributes']);
        self::assertEquals("zpineiro", $result['Attributes']['test'][0]);
    }


    /**
     * Test no replace but already exists attribute.
     */
    public function testNoReplace(): void
    {
        $config = [
            'test' => [
                'url' => $this->url,
                'jsonpath' => 'data.0.username',
            ],
        ];
        $initialState = [
            'Attributes' => [
                'test' => 'a',
            ],
        ];
        $result = $this->processFilter($config, $initialState);
        self::assertArrayHasKey("test", $result['Attributes']);
        self::assertCount(2, $result['Attributes']['test']);
        self::assertEquals("a", $result['Attributes']['test'][0]);
        self::assertEquals("zpineiro", $result['Attributes']['test'][1]);
    }


    /**
     * Test no replace but already exists attribute as array.
     */
    public function testNoReplaceArray(): void
    {
        $config = [
            'test' => [
                'url' => $this->url,
                'jsonpath' => 'data.0.username',
            ],
        ];
        $initialState = [
            'Attributes' => [
                'test' => ['a', 'b'],
            ],
        ];
        $result = $this->processFilter($config, $initialState);
        self::assertArrayHasKey("test", $result['Attributes']);
        self::assertCount(3, $result['Attributes']['test']);
        self::assertEquals("a", $result['Attributes']['test'][0]);
        self::assertEquals("b", $result['Attributes']['test'][1]);
        self::assertEquals("zpineiro", $result['Attributes']['test'][2]);
    }


    /**
     * Test replace false but already exists attribute.
     */
    public function testReplaceFalse(): void
    {
        $config = [
            'test' => [
                'url' => $this->url,
                'jsonpath' => 'data.0.username',
                'replace' => false,
            ],
        ];
        $initialState = [
            'Attributes' => [
                'test' => 'a',
            ],
        ];
        $result = $this->processFilter($config, $initialState);
        self::assertArrayHasKey("test", $result['Attributes']);
        self::assertCount(2, $result['Attributes']['test']);
        self::assertEquals("a", $result['Attributes']['test'][0]);
        self::assertEquals("zpineiro", $result['Attributes']['test'][1]);
    }


    /**
     * Test obtain a new external attribute.
     */
    public function testExternalAttribute(): void
    {
        $config = [
            'test' => [
                'url' => $this->url,
                'jsonpath' => 'data.0.username',
            ],
        ];
        $initialState = [
            'Attributes' => [],
        ];
        $result = $this->processFilter($config, $initialState);
        self::assertNotEquals($initialState, $result);
        self::assertArrayHasKey("test", $result['Attributes']);
        self::assertEquals("zpineiro", $result['Attributes']['test'][0]);
    }


    /**
     * Test obtain a new external attribute not responding url.
     */
    public function testUrlNotResponding(): void
    {
        $config = [
            'test' => [
                'url' => $this->wrongUrl,
                'jsonpath' => 'data.0.username',
            ],
        ];
        $initialState = [
            'Attributes' => [],
        ];
        $this->expectException(Error\Exception::class);
        $this->expectExceptionMessage("AttributeAddExternal: failed to fetch '$this->wrongUrl'");
        $this->processFilter($config, $initialState);
    }


    /**
     * Test a non-2xx response from the external URL aborts processing.
     */
    public function testUrlServerError(): void
    {
        $config = [
            'test' => [
                'url' => $this->serverErrorUrl,
                'jsonpath' => 'data.0.username',
            ],
        ];
        $initialState = [
            'Attributes' => [],
        ];
        $this->expectException(Error\Exception::class);
        $this->expectExceptionMessage("AttributeAddExternal: failed to fetch '$this->serverErrorUrl'");
        $this->processFilter($config, $initialState);
    }


    /**
     * Test obtain a new external attribute invalid jsonpath.
     */
    public function testinvalidJsonPath(): void
    {
        $config = [
            'test' => [
                'url' => $this->url,
                'jsonpath' => 'xx',
            ],
        ];
        $initialState = [
            'Attributes' => [],
        ];
        $this->expectException(Error\Exception::class);
        $this->expectExceptionMessage("AttributeAddExternal: invalid path 'xx'");
        $this->processFilter($config, $initialState);
        self::fail();
    }


    /**
     * Test obtain a new external attribute invalid json response.
     */
    public function testinvalidJson(): void
    {
        $config = [
            'test' => [
                'url' => 'https://www.google.es',
                'jsonpath' => 'xx',
            ],
        ];
        $initialState = [
            'Attributes' => [],
        ];
        $this->expectException(Error\Exception::class);
        $msg = "AttributeAddExternal: failed to decode response from 'https://www.google.es'";
        $this->expectExceptionMessage($msg);
        $this->processFilter($config, $initialState);
    }


    /**
     * Test obtain a new external attribute with parameters.
     */
    public function testExternalAttributeParameter(): void
    {
        $config = [
            'test' => [
                'url' => 'https://fakerapi.it/api/v1/users?_quantity=1&_locale=es_ES',
                'jsonpath' => 'data.0.username',
                'parameters' => [
                    '_seed' => 'userSeed',
                ],
            ],
        ];
        $initialState = [
            'Attributes' => [
                'userSeed' => '1',
            ],
        ];
        $result = $this->processFilter($config, $initialState);
        self::assertNotEquals($initialState, $result);
        self::assertArrayHasKey("test", $result['Attributes']);
        self::assertEquals("zpineiro", $result['Attributes']['test'][0]);
    }


    /**
     * Test obtain a new external attribute with parameters.
     */
    public function testExternalAttributeParameterAdd(): void
    {
        $config = [
            'test' => [
                'url' => 'https://fakerapi.it/api/v1/',
                'jsonpath' => 'data.0.username',
                'parameters' => [
                    '' => 'field',
                    '_seed' => 'userSeed',
                    '_quantity' => 'quantity',
                    '_locale' => 'locale',
                ],
            ],
        ];
        $initialState = [
            'Attributes' => [
                'userSeed' => '1',
                'quantity' => '1',
                'locale' => 'es_ES',
                'field' => ['users'],
            ],
        ];
        $result = $this->processFilter($config, $initialState);
        self::assertNotEquals($initialState, $result);
        self::assertArrayHasKey("test", $result['Attributes']);
        self::assertEquals("zpineiro", $result['Attributes']['test'][0]);
    }


    /**
     * Test obtain a new external attribute with parameters not in attributes.
     */
    public function testParameterNotInAttrubites(): void
    {
        $config = [
            'test' => [
                'url' => $this->url,
                'jsonpath' => 'data.0.username',
                'parameters' => [
                    '_seed' => 'userSeed',
                ],
            ],
        ];
        $initialState = [
            'Attributes' => [
                'user' => '1',
            ],
        ];
        $this->expectException(Error\Exception::class);
        $msg = "AttributeAddExternal: parameter not found in attributes 'userSeed'";
        $this->expectExceptionMessage($msg);
        $this->processFilter($config, $initialState);
    }


    /**
     * Test obtain a new external attribute with context.
     */
    public function testExternalAttributeContext(): void
    {
        $config = [
            'test' => [
                'url' => $this->url,
                'jsonpath' => 'data.0.username',
                'context' => [
                    'headers' => [
                        'Authorization' => 'Bearer yourApiKey',
                    ],
                ],
            ],
        ];
        $initialState = [
            'Attributes' => [],
        ];
        $result = $this->processFilter($config, $initialState);
        self::assertNotEquals($initialState, $result);
        self::assertArrayHasKey("test", $result['Attributes']);
        self::assertEquals("zpineiro", $result['Attributes']['test'][0]);
        self::assertSame(
            ['Authorization: Bearer yourApiKey'],
            $this->lastRequestOptions['normalized_headers']['authorization'] ?? null,
            'context headers must be sent with the request',
        );
    }
}
