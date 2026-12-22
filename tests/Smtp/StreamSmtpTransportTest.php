<?php

declare(strict_types=1);

namespace EmailValidator\Tests\Smtp;

use EmailValidator\Smtp\SmtpConnection;
use EmailValidator\Smtp\StreamSmtpTransport;
use PHPUnit\Framework\TestCase;

/**
 * Usa socket veri, ma solo su loopback.
 */
final class StreamSmtpTransportTest extends TestCase
{
    /** @var resource */
    private $server;

    private int $port;

    #[\Override]
    protected function setUp(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($server);
        $this->server = $server;

        $name = (string) stream_socket_get_name($server, remote: false);
        $this->port = (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            fclose($this->server);
        }
    }

    public function testExchangesLines(): void
    {
        [$connection, $peer] = $this->open();
        fwrite($peer, "220 ready\r\n250 bare\n");

        $this->assertSame('220 ready', $connection->readLine());
        $this->assertSame('250 bare', $connection->readLine());
        $this->assertTrue($connection->writeLine('QUIT'));
        $this->assertSame("QUIT\r\n", fgets($peer));
    }

    public function testReturnsNullWhenPeerCloses(): void
    {
        [$connection, $peer] = $this->open();
        fwrite($peer, '220 trunc');
        fclose($peer);

        $this->assertNull($connection->readLine());
    }

    public function testDeadlineCoversTheWholeConnection(): void
    {
        [$connection, $peer] = $this->open(0.1);
        fwrite($peer, '2');
        $start = hrtime(as_number: true);

        $this->assertNull($connection->readLine());
        // Scaduta: nuovi dati non riaprono la finestra di lettura
        fwrite($peer, "20 late\r\n");
        $this->assertNull($connection->readLine());
        $this->assertLessThan(2_000_000_000, hrtime(as_number: true) - $start);
    }

    public function testRejectsOverlongLine(): void
    {
        [$connection, $peer] = $this->open();
        fwrite($peer, str_repeat('a', 5000));

        $this->assertNull($connection->readLine());
    }

    public function testWriteFailsAfterPeerReset(): void
    {
        [$connection, $peer] = $this->open();
        stream_socket_shutdown($peer, STREAM_SHUT_RDWR);
        fclose($peer);

        // La prima scrittura provoca il RST, le successive falliscono
        $written = true;
        for ($i = 0; $i < 50 && $written; ++$i) {
            $written = $connection->writeLine('NOOP');
            usleep(1000);
        }

        $this->assertFalse($written);
    }

    public function testCloseIsIdempotent(): void
    {
        [$connection, $peer] = $this->open();
        $connection->close();
        $connection->close();

        $this->assertFalse(fgets($peer));
    }

    public function testReturnsNullWhenConnectionIsRefused(): void
    {
        fclose($this->server);

        $this->assertNotInstanceOf(
            SmtpConnection::class,
            (new StreamSmtpTransport())->connect('127.0.0.1', $this->port, 1.0),
        );
        $this->assertNotInstanceOf(
            SmtpConnection::class,
            (new StreamSmtpTransport())->connect('::1', $this->port, 1.0),
        );
    }

    /**
     * @return array{SmtpConnection, resource}
     */
    private function open(float $timeout = 5.0): array
    {
        $connection = (new StreamSmtpTransport())->connect('127.0.0.1', $this->port, $timeout);
        $this->assertInstanceOf(SmtpConnection::class, $connection);

        $peer = stream_socket_accept($this->server, 1.0);
        $this->assertIsResource($peer);
        stream_set_timeout($peer, 1);

        return [$connection, $peer];
    }
}
