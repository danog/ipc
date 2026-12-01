<?php declare(strict_types=1);

namespace Amp\Ipc;

use Amp\ByteStream\ReadableResourceStream;
use Amp\ByteStream\WritableResourceStream;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\DeferredFuture;
use Amp\Ipc\Sync\ChannelInitAck;
use Amp\Ipc\Sync\ChannelledSocket;
use Amp\Serialization\Serializer;
use Amp\TimeoutCancellation;
use AssertionError;
use Revolt\EventLoop;

/**
 * Create IPC server.
 *
 * @param string $uri Local endpoint on which to listen for requests
 * @param ?Serializer $serializer The serializer that the clients use too, see IpcServer
 * @param int $maxLength The longest packet to accept in bytes, 0 for no limit
 * @param ?int $permissions The permissions of the UNIX socket or FIFO, see IpcServer
 */
function listen(
    string $uri,
    ?Serializer $serializer = null,
    int $maxLength = 0,
    ?int $permissions = null,
): IpcServer {
    return new IpcServer($uri, IpcServer::TYPE_AUTO, $serializer, $maxLength, $permissions);
}

/**
 * Connect to IPC server.
 *
 * @param string $uri URI
 * @param ?Serializer $serializer The serializer of the server
 * @param int $maxLength The longest packet to accept in bytes, 0 for no limit
 */
function connect(
    string $uri,
    ?Cancellation $cancellation = null,
    ?Serializer $serializer = null,
    int $maxLength = 0,
): ChannelledSocket {
    if (!\file_exists($uri)) {
        throw new \RuntimeException("The endpoint does not exist!");
    }

    do {
        $type = \filetype($uri);
        if ($type !== 'fifo') {
            if ($type === 'file') {
                $uri = \file_get_contents($uri);
                if ($uri === false) {
                    throw new \RuntimeException("Could not read the URI file of the endpoint!");
                }
                if (\PHP_OS_FAMILY === 'Windows' && \str_starts_with($uri, 'unix://')) {
                    $socket = connectUnixWindows(\substr($uri, 7));
                    return new ChannelledSocket(
                        new ReadableResourceStream($socket),
                        new WritableResourceStream($socket),
                        $serializer,
                        $maxLength,
                    );
                }
            } else {
                $uri = "unix://$uri";
            }
            $socket = connectStream($uri, $cancellation);
            return new ChannelledSocket(
                new ReadableResourceStream($socket),
                new WritableResourceStream($socket),
                $serializer,
                $maxLength,
            );
        }

        $suffix = \bin2hex(\random_bytes(10));
        $prefix = \sys_get_temp_dir()."/amp-".$suffix.".fifo";

        if (\strlen($prefix) > 0xFFFF) {
            throw new \RuntimeException('Prefix is too long!');
        }

        $sockets = [];

        foreach ([
            $prefix."2",
            $prefix."1",
        ] as $k => $socket) {
            if (!\posix_mkfifo($socket, 0777)) {
                throw new \RuntimeException('Could not create FIFO client socket!');
            }

            \register_shutdown_function(static function () use ($socket): void {
                try {
                    @\unlink($socket);
                } catch (\Throwable) {
                }
            });

            $fifo = \fopen($socket, 'r+'); // Open in r+w mode to prevent blocking if there is no reader
            if (!$fifo) {
                throw new \RuntimeException("Could not open FIFO client socket");
            }
            $sockets[$k] = $fifo;
        }

        if (!$tempSocket = \fopen($uri, 'r+')) { // Open in r+w mode to prevent blocking if there is no reader
            throw new \RuntimeException("Could not connect to FIFO server");
        }
        \stream_set_blocking($tempSocket, false);
        \stream_set_write_buffer($tempSocket, 0);

        if (\in_array(\fwrite($tempSocket, \pack('v', \strlen($prefix)).$prefix), [false, 0], true)) {
            \fclose($tempSocket);
            unset($tempSocket);
            throw new \RuntimeException("Failure sending request to FIFO server");
        }
        \fclose($tempSocket);
        unset($tempSocket);

        $socket = new ChannelledSocket(
            new ReadableResourceStream($sockets[0]),
            new WritableResourceStream($sockets[1]),
            $serializer,
            $maxLength,
        );

        try {
            $result = $socket->receive(
                $cancellation
                ? new CompositeCancellation(
                    $cancellation,
                    new TimeoutCancellation(0.5)
                )
                : new TimeoutCancellation(0.5)
            );
            if (!$result instanceof ChannelInitAck) {
                throw new \RuntimeException('Missing init ack!');
            }
            return $socket;
        } catch (CancelledException $e) {
            if ($cancellation?->isRequested()) {
                throw $e;
            }
        }
    } while (true);

    throw new AssertionError("Unreachable!");
}

/**
 * Connect to a UNIX or TCP socket without blocking the event loop.
 *
 * @internal
 *
 * @return resource
 */
function connectStream(string $uri, ?Cancellation $cancellation)
{
    $errno = 0;
    $errstr = '';
    try {
        $socket = @\stream_socket_client(
            $uri,
            $errno,
            $errstr,
            0,
            \STREAM_CLIENT_CONNECT | \STREAM_CLIENT_ASYNC_CONNECT,
        );
    } catch (\Throwable $e) {
        throw new \RuntimeException("Could not connect to IPC socket", 0, $e);
    }
    if (!$socket) {
        throw new \RuntimeException("Could not connect to IPC socket Errno: $errno; $errstr");
    }
    \stream_set_blocking($socket, false);
    if (!\str_starts_with($uri, 'tcp://')) {
        return $socket;
    }

    $connected = new DeferredFuture;
    $watcher = EventLoop::onWritable($socket, static function (string $watcher) use ($connected): void {
        EventLoop::cancel($watcher);
        $connected->complete();
    });
    try {
        $timeout = new TimeoutCancellation(5);
        $connected->getFuture()->await($cancellation ? new CompositeCancellation($cancellation, $timeout) : $timeout);
    } catch (CancelledException $e) {
        \fclose($socket);
        $cancellation?->throwIfRequested();
        throw new \RuntimeException("Could not connect to IPC socket: timeout", 0, $e);
    } finally {
        EventLoop::cancel($watcher);
    }
    if (\stream_socket_get_name($socket, true) === false) {
        \fclose($socket);
        throw new \RuntimeException("Could not connect to IPC socket");
    }
    return $socket;
}

/**
 * Connect to a UNIX socket on Windows, where PHP streams don't support AF_UNIX (see IpcServer::listenUnixWindows).
 *
 * @internal
 *
 * @return resource
 */
function connectUnixWindows(string $path)
{
    if (!\extension_loaded('sockets')) {
        throw new \RuntimeException("The sockets extension is required to connect to the IPC socket $path");
    }
    $socket = \socket_create(\AF_UNIX, \SOCK_STREAM, 0);
    if (!$socket) {
        throw new \RuntimeException("Could not create IPC socket: ".\socket_strerror(\socket_last_error()));
    }
    try {
        $connected = \socket_connect($socket, $path);
    } catch (\Throwable $e) {
        \socket_close($socket);
        throw new \RuntimeException("Could not connect to IPC socket $path", 0, $e);
    }
    if (!$connected) {
        $error = \socket_strerror(\socket_last_error($socket));
        \socket_close($socket);
        throw new \RuntimeException("Could not connect to IPC socket $path: $error");
    }
    return exportSocket($socket);
}

/**
 * Export a UNIX socket of ext-sockets to a stream.
 *
 * On Windows, socket_export_stream() warns that there's no unix:// transport before falling back to a generic socket
 * stream, which works: silence the warning, which error handlers (that may ignore @) would turn into an exception.
 *
 * @internal
 *
 * @return resource
 */
function exportSocket(\Socket $socket)
{
    \set_error_handler(static fn (): bool => true);
    try {
        $stream = \socket_export_stream($socket);
    } finally {
        \restore_error_handler();
    }
    if ($stream === false) {
        throw new \RuntimeException("Could not export the IPC socket to a stream");
    }
    return $stream;
}

/**
 * Accept a connection on a non-blocking ext-sockets listener, without the warning of a spurious wakeup.
 *
 * @internal
 */
function acceptSocket(\Socket $listener): ?\Socket
{
    \set_error_handler(static fn (): bool => true);
    try {
        return \socket_accept($listener) ?: null;
    } finally {
        \restore_error_handler();
    }
}
