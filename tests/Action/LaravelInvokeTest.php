<?php
/*
 * Fusio - Self-Hosted API Management for Builders.
 * For the current version and information visit <https://www.fusio-project.org/>
 *
 * Copyright (c) Christoph Kappestein <christoph.kappestein@gmail.com>
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *     http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 */

namespace Fusio\Adapter\Laravel\Tests\Action;

use Fusio\Adapter\Laravel\Action\LaravelInvoke;
use Fusio\Adapter\Laravel\Adapter;
use Fusio\Engine\Test\EngineTestCaseTrait;
use PHPUnit\Framework\TestCase;
use PSX\Http\Environment\HttpResponseInterface;
use PSX\Record\Record;

/**
 * LaravelInvokeTest
 *
 * @author  Christoph Kappestein <christoph.kappestein@gmail.com>
 * @license http://www.apache.org/licenses/LICENSE-2.0
 * @link    https://www.fusio-project.org/
 */
class LaravelInvokeTest extends TestCase
{
    use EngineTestCaseTrait;

    protected function getAdapterClass(): string
    {
        return Adapter::class;
    }

    public function testGet(): void
    {
        $response = $this->invoke('GET', '/api/echo', parameters: ['foo' => 'bar']);
        $data = $this->decode($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeader('Content-Type'));
        $this->assertSame(['foo' => 'bar'], $data['query']);
        $this->assertSame('', $data['content']);
    }

    public function testPost(): void
    {
        $data = $this->decode($this->invoke('POST', '/api/echo', parameters: ['page' => '2'], payload: ['name' => 'alice']));

        $this->assertSame(['name' => 'alice'], $data['json']);
        $this->assertSame(['page' => '2'], $data['query']);
        $this->assertSame([], $data['post']);
        $this->assertSame('application/json', $data['headers']['content-type']);
        $this->assertSame('application/json', $data['headers']['accept']);
    }

    public function testHeaders(): void
    {
        $data = $this->decode($this->invoke('GET', '/api/echo', headers: ['Authorization' => 'Bearer foo', 'Accept' => 'text/html', 'Host' => 'fusio.test']));

        $this->assertSame('Bearer foo', $data['headers']['authorization']);
        $this->assertSame('application/json', $data['headers']['accept']);
        $this->assertSame('localhost', $data['headers']['host']);
    }

    public function testPlaceholder(): void
    {
        $data = $this->decode($this->invoke('GET', '/api/:id/:id_type/:name', uriFragments: ['id' => 42, 'id_type' => 'abc', 'name' => 'a?b=1/c']));

        $this->assertSame('/api/42/abc/a%3Fb%3D1%2Fc', $data['path']);
        $this->assertArrayNotHasKey('b', $data['query']);
    }

    public function testStreamedResponse(): void
    {
        $response = $this->invoke('GET', '/stream');

        $this->assertSame('foobar', $response->getBody());
        $this->expectOutputString('');
    }

    public function testCookies(): void
    {
        $response = $this->invoke('GET', '/cookie');

        $this->assertCount(2, $response->getHeaders()['set-cookie']);
    }

    /**
     * @param array<string, mixed> $uriFragments
     * @param array<string, mixed> $parameters
     * @param array<string, mixed> $headers
     * @param array<string, mixed> $payload
     */
    private function invoke(string $method, string $path, array $uriFragments = [], array $parameters = [], array $headers = [], array $payload = []): HttpResponseInterface
    {
        $action = $this->getActionFactory()->factory(LaravelInvoke::class);

        return $action->handle(
            $this->getRequest($method, $uriFragments, $parameters, $headers, Record::from($payload)),
            $this->getParameters(['base_dir' => __DIR__ . '/../Fixture/laravel', 'path' => $path, 'method' => $method]),
            $this->getContext()
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(HttpResponseInterface $response): array
    {
        return json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
