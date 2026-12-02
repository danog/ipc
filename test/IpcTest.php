<?php declare(strict_types=1);

namespace Amp\Ipc\Test;

use Amp\CancelledException;
use Amp\Ipc\IpcServer;
use Amp\Ipc\Sync\ChannelException;
use Amp\Ipc\Sync\ChannelledSocket;
use Amp\Ipc\Sync\SerializationException;
use Amp\PHPUnit\AsyncTestCase;
use Amp\Process\Process;
use Amp\Serialization\JsonSerializer;
use Amp\Serialization\PassthroughSerializer;

use Amp\TimeoutCancellation;

use function Amp\async;
use function Amp\ByteStream\buffer;
use function Amp\ByteStream\splitLines;
use function Amp\delay;
use function Amp\Ipc\connect;

class IpcTest extends AsyncTestCase
{
    /** @dataProvider provideUriType */
    public function testBasicIPC(string $uri, int $type)
    {
        $process = Process::start([PHP_BINARY, __DIR__.'/Fixtures/server.php', $uri, $type]);

        foreach (splitLines($process->getStdout()) as $recvUri) {
            break;
        }
        if ($uri) {
            $this->assertEquals($uri, $recvUri);
        }

        $client = connect($recvUri);
        $this->assertInstanceOf(ChannelledSocket::class, $client);

        $client->send('ping');
        $this->assertEquals('pong', $client->receive());

        $client->disconnect();

        $this->assertEquals(0, $process->join());
    }

    /** @dataProvider provideUriType */
    public function testIPCDisconectWhileReading(string $uri, int $type)
    {
        $process = Process::start([PHP_BINARY, __DIR__.'/Fixtures/echoServer.php', $uri, $type]);

        foreach (splitLines($process->getStdout()) as $recvUri) {
            break;
        }
        if ($uri) {
            $this->assertEquals($uri, $recvUri);
        }

        $client = connect($recvUri);
        $this->assertInstanceOf(ChannelledSocket::class, $client);

        async(
            static function () use ($client) {
                while ($client->receive());
            }
        );
        $client->disconnect();

        $this->assertEquals(0, $process->join());
    }

    /**
     * A pending receive() of an unreferenced socket doesn't keep the event loop running.
     *
     * @dataProvider provideUriType
     */
    public function testUnreferencedPendingReceive(string $uri, int $type)
    {
        $process = Process::start([PHP_BINARY, __DIR__.'/Fixtures/pendingReceive.php', $type, 'unreference']);
        $this->assertSame('started', buffer($process->getStdout(), new TimeoutCancellation(5)));
        $this->assertSame(0, $process->join(new TimeoutCancellation(5)));

        // Referenced (the default), the same script waits for the read.
        $process = Process::start([PHP_BINARY, __DIR__.'/Fixtures/pendingReceive.php', $type, 'reference']);
        $this->assertSame('started', $process->getStdout()->read(new TimeoutCancellation(5)));
        delay(1);
        $this->assertTrue($process->isRunning());
        $process->kill();
        $process->join();
    }

    public function testWindowsPrefersUnixSockets()
    {
        if (\PHP_OS_FAMILY !== 'Windows' || !\extension_loaded('sockets')) {
            $this->markTestSkipped('Requires Windows and ext-sockets');
        }
        $server = new IpcServer(\sys_get_temp_dir().'/'.\bin2hex(\random_bytes(10)));
        $this->assertStringStartsWith('unix://', \file_get_contents($server->getUri()));

        $accepted = async($server->accept(...));
        $client = connect($server->getUri());
        $socket = $accepted->await();

        $client->send('ping');
        $this->assertEquals('ping', $socket->receive());
        $socket->send('pong');
        $this->assertEquals('pong', $client->receive());

        $client->disconnect();
        $this->assertNull($socket->receive());

        $server->close();
        $this->assertFileDoesNotExist($server->getUri());
    }

    /**
     * Since PHP 8, @ doesn't set error_reporting() to 0: error handlers that only check for that ignore it.
     *
     * @dataProvider provideUriType
     */
    public function testErrorHandlerIgnoringSilence(string $uri, int $type)
    {
        \set_error_handler(static function (int $errno, string $errstr): bool {
            if (\error_reporting() === 0) {
                return false;
            }
            throw new \ErrorException($errstr, 0, $errno);
        });
        try {
            $server = new IpcServer($uri, $type);
            $accepted = async($server->accept(...));
            $client = connect($server->getUri());
            $socket = $accepted->await();

            $client->send('ping');
            $this->assertEquals('ping', $socket->receive());

            $client->disconnect();
            $server->close();
        } finally {
            \restore_error_handler();
        }
    }

    /**
     * @dataProvider provideUriType
     */
    public function testSerializer(string $uri, int $type)
    {
        $serializer = JsonSerializer::withAssociativeArrays();
        $server = new IpcServer($uri, $type, $serializer);
        $accepted = async($server->accept(...));
        $client = connect($server->getUri(), serializer: $serializer);
        $socket = $accepted->await();

        foreach (['ping', ['a' => 1], '', null, false] as $data) {
            $client->send(['data' => $data]);
            $this->assertSame(['data' => $data], $socket->receive());
        }

        $client->disconnect();
        $this->assertNull($socket->receive());
        $server->close();
    }

    /**
     * With a serializer, the other end can't create objects.
     *
     * @dataProvider provideUriType
     */
    public function testSerializerDoesNotUnserializeObjects(string $uri, int $type)
    {
        $server = new IpcServer($uri, $type, JsonSerializer::withAssociativeArrays());
        $accepted = async($server->accept(...));
        if (!($type & IpcServer::TYPE_FIFO)) {
            $client = connect($server->getUri());
        } else {
            // The server acknowledges the connection of a FIFO in its own format
            $client = connect($server->getUri(), serializer: new PassthroughSerializer);
        }
        $socket = $accepted->await();

        CreatedObject::$created = false;
        $client->send($type & IpcServer::TYPE_FIFO ? \serialize(new CreatedObject) : new CreatedObject);
        try {
            $socket->receive();
            $this->fail('The object should have been rejected');
        } catch (SerializationException) {
        }
        $this->assertFalse(CreatedObject::$created);

        $client->disconnect();
        $server->close();
    }

    /**
     * @dataProvider provideUriType
     */
    public function testMaxLength(string $uri, int $type)
    {
        $server = new IpcServer($uri, $type, maxLength: 100);
        $accepted = async($server->accept(...));
        $client = connect($server->getUri());
        $socket = $accepted->await();

        $client->send('short');
        $this->assertSame('short', $socket->receive());

        $client->send(\str_repeat('a', 200));
        try {
            $socket->receive();
            $this->fail('The packet should have been rejected');
        } catch (ChannelException $e) {
            $this->assertStringContainsString('the maximum is 100 bytes', $e->getMessage());
        }

        $client->disconnect();
        $server->close();
    }

    /**
     * @dataProvider provideUriType
     */
    public function testCancelledReceive(string $uri, int $type)
    {
        $server = new IpcServer($uri, $type);
        $accepted = async($server->accept(...));
        $client = connect($server->getUri());
        $socket = $accepted->await();

        try {
            $client->receive(new TimeoutCancellation(0.05));
            $this->fail('Should have been cancelled');
        } catch (CancelledException) {
        }

        $socket->send('late');
        $this->assertSame('late', $client->receive(new TimeoutCancellation(5)));

        $client->disconnect();
        $server->close();
    }

    private static function acl(string $path): string
    {
        \exec('icacls '.\escapeshellarg($path), $output);
        return \implode("\n", $output);
    }

    public function testPermissions()
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            // A directory whose files every user can access
            $shared = \sys_get_temp_dir().'\\amp-ipc-shared-'.\bin2hex(\random_bytes(8));
            \mkdir($shared);
            \exec('icacls '.\escapeshellarg($shared).' /grant '.\escapeshellarg('*S-1-5-32-545:(OI)(CI)F'), $output, $code);
            $this->assertSame(0, $code, \implode("\n", $output));
            \touch($shared.'\\file');
            $this->assertStringContainsString('BUILTIN\\Users:(I)(F)', self::acl($shared.'\\file'));
            \unlink($shared.'\\file');

            $server = new IpcServer($shared.'\\uri', permissions: 0600);
            $path = \substr((string) \file_get_contents($server->getUri()), \strlen('unix://'));
            $acl = self::acl($path);
            // One entry, for the current user
            $this->assertSame(1, \substr_count($acl, ':('), $acl);
            $this->assertStringContainsString(' '.\trim((string) \shell_exec('whoami')).':(', \strtolower($acl));

            $accepted = async($server->accept(...));
            $client = connect($server->getUri());
            $client->send('ping');
            $this->assertSame('ping', $accepted->await()->receive());
            $client->disconnect();
            $server->close();
            $this->assertDirectoryDoesNotExist(\dirname($path));
            \rmdir($shared);

            $this->expectExceptionMessage('On Windows, permissions can only be given to the current user');
            new IpcServer(permissions: 0660);
        }

        $types = [IpcServer::TYPE_AUTO, IpcServer::TYPE_UNIX];
        if (\PHP_OS_FAMILY === 'Linux') {
            $types []= IpcServer::TYPE_FIFO;
        }
        $umask = \umask();
        foreach ($types as $type) {
            $server = new IpcServer(type: $type, permissions: 0600);
            $this->assertSame(0600, \fileperms($server->getUri()) & 0777);
            $this->assertSame($umask, \umask());

            $accepted = async($server->accept(...));
            $client = connect($server->getUri());
            $client->send('ping');
            $this->assertSame('ping', $accepted->await()->receive());
            $client->disconnect();
            $server->close();
        }

        $this->expectExceptionMessage('Permissions are not supported with TCP');
        new IpcServer(type: IpcServer::TYPE_TCP, permissions: 0600);
    }

    /**
     * connect() doesn't block the event loop while the server doesn't accept.
     */
    public function testConnectDoesNotBlock()
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Not a stream on Windows');
        }

        $server = new IpcServer(type: IpcServer::TYPE_UNIX);
        $start = \microtime(true);
        $clients = [];
        try {
            // More than the server's queue holds
            for ($i = 0; $i < 10000; $i++) {
                $clients []= connect($server->getUri());
            }
        } catch (\RuntimeException) {
        }
        $this->assertLessThan(3, \microtime(true) - $start);
        foreach ($clients as $client) {
            $client->disconnect();
        }
        $server->close();
    }

    public function provideUriType(): \Generator
    {
        foreach (['', \sys_get_temp_dir().'/pony', \sys_get_temp_dir().'/'.\str_repeat('a', 200)] as $uri) {
            if (\strncasecmp(\PHP_OS, "WIN", 3) === 0) {
                yield [$uri, IpcServer::TYPE_AUTO];
                yield [$uri, IpcServer::TYPE_TCP];
                if (\extension_loaded('sockets')) {
                    yield [$uri, IpcServer::TYPE_UNIX];
                }
            } else {
                yield [$uri, IpcServer::TYPE_AUTO];
                yield [$uri, IpcServer::TYPE_TCP];
                if (\strlen($uri) < 200) {
                    yield [$uri, IpcServer::TYPE_UNIX];
                }
                if (\strncasecmp(\PHP_OS, "LINUX", 5) === 0) {
                    yield [$uri, IpcServer::TYPE_FIFO];
                }
            }
        }
    }
}

final class CreatedObject
{
    public static bool $created = false;

    public function __serialize(): array
    {
        return [];
    }

    public function __unserialize(array $data): void
    {
        self::$created = true;
    }
}
