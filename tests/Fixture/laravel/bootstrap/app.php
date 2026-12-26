<?php

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

$kernel = new class {
    public function handle(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        if ($request->getPathInfo() === '/stream') {
            return new StreamedResponse(function () {
                echo 'foo';
                ob_flush();
                echo 'bar';
            });
        }

        if ($request->getPathInfo() === '/cookie') {
            return new Response('', 200, ['Set-Cookie' => ['a=1', 'b=2']]);
        }

        return new JsonResponse([
            'path' => $request->getPathInfo(),
            'query' => $request->query->all(),
            'post' => $request->request->all(),
            'json' => $request->json()->all(),
            'content' => $request->getContent(),
            'headers' => array_map(fn (array $values) => $values[0], $request->headers->all()),
        ]);
    }

    public function terminate(Request $request, \Symfony\Component\HttpFoundation\Response $response): void
    {
    }
};

return new class($kernel) {
    public function __construct(private object $kernel)
    {
    }

    public function make(string $abstract): object
    {
        return $this->kernel;
    }
};
