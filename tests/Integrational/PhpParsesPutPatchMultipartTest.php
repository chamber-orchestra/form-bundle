<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The README relies on this: on PHP 8.4+ Request::createFromGlobals() fills request/files for PUT and PATCH
 * multipart bodies too (request_parse_body()), so handleApiCall() needs no special case for them.
 */
final class PhpParsesPutPatchMultipartTest extends TestCase
{
    /** @var resource|null */
    private $server;

    protected function tearDown(): void
    {
        if (\is_resource($this->server)) {
            \proc_terminate($this->server);
            \proc_close($this->server);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function methods(): iterable
    {
        yield 'PUT' => ['PUT'];
        yield 'PATCH' => ['PATCH'];
        yield 'POST' => ['POST'];
    }

    #[DataProvider('methods')]
    public function testMultipartBodyIsParsedIntoRequestAndFiles(string $method): void
    {
        $port = $this->startServer();
        $boundary = 'XBOUNDARYX';
        $body = "--$boundary\r\nContent-Disposition: form-data; name=\"title\"\r\n\r\nhi\r\n"
            ."--$boundary\r\nContent-Disposition: form-data; name=\"n[a]\"\r\n\r\n1\r\n"
            ."--$boundary\r\nContent-Disposition: form-data; name=\"f\"; filename=\"a.txt\"\r\nContent-Type: text/plain\r\n\r\ncontent\r\n"
            ."--$boundary--\r\n";

        $response = \file_get_contents("http://127.0.0.1:$port/", false, \stream_context_create(['http' => [
            'method' => $method,
            'header' => "Content-Type: multipart/form-data; boundary=$boundary",
            'content' => $body,
            'ignore_errors' => true,
        ]]));

        self::assertIsString($response);
        self::assertSame(
            ['method' => $method, 'request' => ['title' => 'hi', 'n' => ['a' => '1']], 'oversized' => false, 'files' => ['f' => 'a.txt']],
            \json_decode($response, true, 512, \JSON_THROW_ON_ERROR),
        );
    }

    public function testOversizedPostIsDroppedByPhpAndDetected(): void
    {
        $port = $this->startServer('1K');
        $response = \file_get_contents("http://127.0.0.1:$port/", false, \stream_context_create(['http' => [
            'method' => 'POST',
            'header' => 'Content-Type: application/x-www-form-urlencoded',
            'content' => 'title='.\str_repeat('a', 4096),
            'ignore_errors' => true,
        ]]));

        self::assertIsString($response);
        // PHP 8.6's built-in server rejects the request itself; older runtimes run the script with an empty POST.
        if (\str_contains($http_response_header[0] ?? '', '413')) {
            self::assertTrue(true);

            return;
        }
        $data = \json_decode($response, true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([], $data['request']);
        self::assertTrue($data['oversized']);
    }

    private function startServer(string $postMaxSize = '8M'): int
    {
        $socket = \stream_socket_server('tcp://127.0.0.1:0');
        if (false === $socket) {
            self::markTestSkipped('Cannot allocate a port.');
        }
        $port = (int) \substr((string) \stream_socket_get_name($socket, false), \strrpos((string) \stream_socket_get_name($socket, false), ':') + 1);
        \fclose($socket);

        $this->server = \proc_open(
            [\PHP_BINARY, '-d', "post_max_size=$postMaxSize", '-S', "127.0.0.1:$port", \dirname(__DIR__).'/Fixtures/dump-request.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        for ($i = 0; $i < 50; ++$i) {
            if ($c = @\fsockopen('127.0.0.1', $port)) {
                \fclose($c);

                return $port;
            }
            \usleep(100_000);
        }
        self::fail('The built-in server did not start.');
    }
}
