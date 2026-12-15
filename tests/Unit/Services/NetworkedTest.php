<?php

namespace Tests\Unit\Services;

use App\Services\API\Networked;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Little Caesars asks every reporting API call to carry x-lce-source: cv-data-export
 * (API Data Update, December 9th, 2026). Without it the bot protection blocks us.
 *
 * Plain PHPUnit: no database needed, only the config the class reads.
 */
class NetworkedTest extends TestCase
{
    private array $history = [];

    private function client(Response ...$responses): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new Client(['handler' => $stack]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $app = new Container();
        $app->instance('config', new Repository(['services' => ['lcegateway' => [
            'portal_server' => 'https://portal.test',
            'username' => 'user',
            'password' => 'secret',
        ]]]));
        Container::setInstance($app);
    }

    protected function tearDown(): void
    {
        Container::setInstance(null);
        parent::tearDown();
    }

    #[Test]
    public function the_token_request_carries_the_source_header(): void
    {
        $http = $this->client(new Response(200, [], json_encode(['access_token' => 'abc'])));

        $token = (new Networked())->fetchAccessToken($http);

        $this->assertSame('abc', $token);
        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://portal.test/Token', (string) $request->getUri());
        $this->assertSame('cv-data-export', $request->getHeaderLine('x-lce-source'));
    }

    #[Test]
    public function the_report_blob_request_carries_the_source_header(): void
    {
        $body = json_encode(json_encode([['ReportBlobUri' => 'https://blob.test/file.zip']]));
        $http = $this->client(new Response(200, [], $body));

        $uri = (new Networked())->getReportBlobUri($http, 'https://portal.test/GetReportBlobs?x=1', 'amx hmac', 'tok');

        $this->assertSame('https://blob.test/file.zip', $uri);
        $request = $this->history[0]['request'];
        $this->assertSame('cv-data-export', $request->getHeaderLine('x-lce-source'));
        $this->assertSame('amx hmac', $request->getHeaderLine('HMacAuthorizationHeader'));
        $this->assertSame('bearer tok', $request->getHeaderLine('Authorization'));
    }
}
