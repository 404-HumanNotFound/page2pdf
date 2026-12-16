<?php

declare(strict_types=1);

namespace Page2Pdf\Client\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Page2Pdf\Client\ErrorType;
use Page2Pdf\Client\Page2PdfClient;
use Page2Pdf\Client\Transport\Psr18Transport;
use Page2Pdf\Client\Transport\Transport;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * Every client test over Guzzle as a PSR-18 client, plus the PSR-specific error mapping.
 */
final class Psr18TransportTest extends ClientTestCase
{
    protected function transport(): Transport
    {
        $factory = new HttpFactory();

        return new Psr18Transport(new Client(['timeout' => 5, 'connect_timeout' => 2, 'stream' => true]), $factory, $factory);
    }

    public function testABufferingClientWorksToo(): void
    {
        $factory = new HttpFactory();
        $client  = new Page2PdfClient(self::$baseUrl, self::KEY, transport: new Psr18Transport(new Client(), $factory, $factory));

        $sink   = fopen('php://temp', 'w+b');
        $result = $client->renderHtml('<p>x</p>', ['filename' => 'big.pdf'], [], null, $sink);

        $this->assertSame($result->contentLength, fstat($sink)['size']);
    }

    public function testTimeoutAndTlsAreRecognisedInNetworkErrors(): void
    {
        $this->assertSame(ErrorType::Timeout, $this->failureFrom('cURL error 28: Operation timed out after 5001 milliseconds')->type);
        $this->assertSame(ErrorType::Tls, $this->failureFrom('cURL error 60: SSL certificate problem: self-signed certificate')->type);
        $this->assertSame(ErrorType::ConnectionFailed, $this->failureFrom('Connection refused')->type);
    }

    public function testARequestHeaderValueNeverReachesTheMessage(): void
    {
        $e = $this->failureFrom('Connection refused');

        $this->assertStringNotContainsString(self::KEY, $e->getMessage());
    }

    /** The failure a render gets when the PSR-18 client throws a network exception with $message. */
    private function failureFrom(string $message): \Page2Pdf\Client\Page2PdfException
    {
        $psr = new class ($message) implements ClientInterface {
            public function __construct(private readonly string $message)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw new class ($this->message, $request) extends RuntimeException implements NetworkExceptionInterface {
                    public function __construct(string $message, private readonly RequestInterface $request)
                    {
                        parent::__construct($message);
                    }

                    public function getRequest(): RequestInterface
                    {
                        return $this->request;
                    }
                };
            }
        };
        $factory = new HttpFactory();
        $client  = new Page2PdfClient('https://pdf.example.com', self::KEY, transport: new Psr18Transport($psr, $factory, $factory));

        return $this->failure(static fn () => $client->renderHtml('<p>x</p>'));
    }
}
