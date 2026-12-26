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

namespace Fusio\Adapter\Laravel\Action;

use Fusio\Engine\ActionAbstract;
use Fusio\Engine\ConfigurableInterface;
use Fusio\Engine\ContextInterface;
use Fusio\Engine\Exception\ConfigurationException;
use Fusio\Engine\Form\BuilderInterface;
use Fusio\Engine\Form\ElementFactoryInterface;
use Fusio\Engine\ParametersInterface;
use Fusio\Engine\Request\HttpRequestContext;
use Fusio\Engine\RequestInterface;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Http\Request;
use PSX\Http\Environment\HttpResponseInterface;
use PSX\Http\Exception\InternalServerErrorException;
use PSX\Json\Parser;

/**
 * LaravelInvoke
 *
 * @author  Christoph Kappestein <christoph.kappestein@gmail.com>
 * @license http://www.apache.org/licenses/LICENSE-2.0
 * @link    https://www.fusio-project.org/
 */
class LaravelInvoke extends ActionAbstract implements ConfigurableInterface
{
    /**
     * Headers which describe the original connection or body and thus are not forwarded to the Laravel app
     */
    private const SKIP_HEADERS = ['accept', 'accept-encoding', 'connection', 'content-length', 'content-type', 'cookie', 'host', 'keep-alive', 'te', 'trailer', 'transfer-encoding', 'upgrade'];

    public function getName(): string
    {
        return 'Laravel-Invoke';
    }

    public function handle(RequestInterface $request, ParametersInterface $configuration, ContextInterface $context): HttpResponseInterface
    {
        $baseDir = $configuration->get('base_dir');
        if (!is_file($baseDir . '/artisan')) {
            throw new ConfigurationException('Provided an invalid Laravel base dir');
        }

        require_once $baseDir . '/vendor/autoload.php';

        $app = require $baseDir . '/bootstrap/app.php';

        $arguments = $request->getArguments();
        $path = $this->replaceDynamicValues($configuration->get('path') ?? throw new ConfigurationException('Provided no path'), $arguments);
        $method = $configuration->get('method') ?? throw new ConfigurationException('Provided no method');

        try {
            $isRead = in_array(strtoupper($method), ['GET', 'HEAD'], true);

            $symfonyRequest = Request::create(
                uri: $this->appendQuery($path, $arguments),
                method: $method,
                server: $this->buildServer($request, $isRead),
                content: $isRead ? null : Parser::encode($request->getPayload()),
            );

            $kernel = $app->make(HttpKernelContract::class);

            $symfonyResponse = $kernel->handle($symfonyRequest);

            $body = $this->readContent($symfonyResponse);

            $kernel->terminate($symfonyRequest, $symfonyResponse);

            return $this->response->build($symfonyResponse->getStatusCode(), $this->buildHeaders($symfonyResponse->headers->all()), $body);
        } catch (\Throwable $e) {
            throw new InternalServerErrorException('Could not invoke controller, got: ' . $e->getMessage(), previous: $e);
        }
    }

    public function configure(BuilderInterface $builder, ElementFactoryInterface $elementFactory): void
    {
        $builder->add($elementFactory->newInput('base_dir', 'Base Directory', 'text', 'The base directory of the laravel app'));
        $builder->add($elementFactory->newInput('path', 'Path', 'text', 'The path passed to the laravel app'));
        $builder->add($elementFactory->newInput('method', 'Method', 'text', 'The method passed to the laravel app'));
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function replaceDynamicValues(string $path, array $arguments): string
    {
        $replacements = [];
        foreach ($arguments as $name => $value) {
            if (is_scalar($value)) {
                $replacements[':' . $name] = rawurlencode((string) $value);
            }
        }

        // strtr prefers the longest key, so ":id" does not match inside of ":id_type"
        return strtr($path, $replacements);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function appendQuery(string $path, array $arguments): string
    {
        $query = http_build_query($arguments);
        if ($query === '') {
            return $path;
        }

        return $path . (str_contains($path, '?') ? '&' : '?') . $query;
    }

    /**
     * Builds the server variables of the Laravel request, in case Fusio was invoked through HTTP we forward the headers
     * of the incoming request
     *
     * @return array<string, string>
     */
    private function buildServer(RequestInterface $request, bool $isRead): array
    {
        $server = [];

        $requestContext = $request->getContext();
        if ($requestContext instanceof HttpRequestContext) {
            foreach ($requestContext->getRequest()->getHeaders() as $name => $values) {
                if (in_array(strtolower($name), self::SKIP_HEADERS, true)) {
                    continue;
                }

                $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = implode(', ', (array) $values);
            }
        }

        $server['HTTP_ACCEPT'] = 'application/json';
        if (!$isRead) {
            $server['CONTENT_TYPE'] = 'application/json';
        }

        return $server;
    }

    /**
     * Streamed and file responses have no content, so we need to capture their output
     */
    private function readContent(object $response): string
    {
        /** @phpstan-ignore method.notFound */
        $content = $response->getContent();
        if ($content !== false) {
            return $content;
        }

        $content = '';
        $level = ob_get_level();

        // the callback also receives chunks in case the app flushes the buffer while streaming
        ob_start(static function (string $chunk) use (&$content): string {
            $content .= $chunk;

            return '';
        });

        try {
            /** @phpstan-ignore method.notFound */
            $response->sendContent();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_flush();
            }
        }

        return $content;
    }

    /**
     * Set-Cookie values can not be joined with a comma, so in case there are multiple cookies we keep the array
     *
     * @param array<string, list<string|null>> $headers
     * @return array<string, list<string>|string>
     */
    private function buildHeaders(array $headers): array
    {
        $result = [];
        foreach ($headers as $name => $values) {
            $values = array_values(array_filter($values, is_string(...)));
            $result[$name] = $name === 'set-cookie' && count($values) > 1 ? $values : implode(', ', $values);
        }

        return $result;
    }
}
