<?php

/*
 * A Slim 4 style front controller for `php -S`, with the folder of traces from
 * PERFBASE_BUFFER. The extension is a stand-in.
 */

require __DIR__ . '/../../vendor/autoload.php';

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Perfbase\SDK\Perfbase;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\Slim\Slim4\PerfbaseMiddleware;
use Perfbase\Slim\Tests\FakeExtension;
use Perfbase\Slim\Tests\FakeHttpClient;
use Psr\Http\Server\RequestHandlerInterface;

$extension = new FakeExtension();
$middleware = new PerfbaseMiddleware([
    'enabled' => true,
    'api_key' => 'test-api-key',
    'sample_rate' => 1.0,
    'sending' => ['mode' => 'file', 'file' => ['path' => (string) getenv('PERFBASE_BUFFER')]],
], static function ($config) use ($extension): Perfbase {
    return new Perfbase($config, $extension, new ApiClient($config, new FakeHttpClient()));
}, $extension);

$response = $middleware->process(ServerRequest::fromGlobals(), new class () implements RequestHandlerInterface {
    public function handle(\Psr\Http\Message\ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
    {
        return new Response(200, [], 'ok');
    }
});

echo $response->getBody();
