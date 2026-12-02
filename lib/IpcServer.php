<?php declare(strict_types=1);

namespace Amp\Ipc;

use Amp\ByteStream\ReadableResourceStream;
use Amp\ByteStream\WritableResourceStream;
use Amp\DeferredFuture;
use Amp\Ipc\Sync\ChannelInitAck;
use Amp\Ipc\Sync\ChannelledSocket;
use Amp\Process\Process;
use Amp\Serialization\Serializer;
use AssertionError;
use Revolt\EventLoop;

use function Amp\async;
use function Amp\ByteStream\buffer;

/**
 * @api
 */
class IpcServer
{
    public const TYPE_AUTO = 0;
    public const TYPE_UNIX = 1 << 0;
    public const TYPE_FIFO = 1 << 1;
    public const TYPE_TCP = 1 << 2;
    /** @var resource|null */
    private $server;

    /** @var DeferredFuture<ChannelledSocket> */
    private ?DeferredFuture $acceptor = null;

    private string $watcher;

    private string $uri;

    /**
     * UNIX socket listening with ext-sockets (Windows), accepted with socket_accept.
     *
     * @psalm-suppress UnusedProperty Read once listening, by the watcher (a copy, see the constructor)
     */
    private ?\Socket $listener = null;

    /** Path of the UNIX socket a Windows URI file points to */
    private ?string $socketPath = null;

    /** Directory that only the current user can access, holding the socket on Windows */
    private ?string $socketDirectory = null;

    /**
     * @param string       $uri  Local endpoint on which to listen for requests
     * @param self::TYPE_* $type Server type
     * @param ?Serializer  $serializer The serializer that the clients use too. The default is serialize(): it lets the
     *                                 clients create any object, so give one unless you trust them
     * @param int          $maxLength The longest packet to accept in bytes, 0 for no limit
     * @param ?int         $permissions The permissions of the UNIX socket or FIFO, such as 0600. TCP isn't used then,
     *                                  since any user of the machine can connect to it. On Windows, only the current
     *                                  user can be given permissions, and the socket needs ext-sockets.
     */
    public function __construct(
        string $uri = '',
        int $type = self::TYPE_AUTO,
        ?Serializer $serializer = null,
        int $maxLength = 0,
        ?int $permissions = null,
    ) {
        if (!$uri) {
            $suffix = \bin2hex(\random_bytes(10));
            $uri = \sys_get_temp_dir()."/amp-ipc-".$suffix.".sock";
        }
        if (\file_exists($uri)) {
            try {
                @\unlink($uri);
            } catch (\Throwable) {
            }
        }
        $this->uri = $uri;

        $isWindows = \PHP_OS_FAMILY === 'Windows';
        $isLinux = \PHP_OS_FAMILY === 'Linux';
        if ($type === self::TYPE_AUTO) {
            $type = self::TYPE_UNIX | self::TYPE_FIFO | self::TYPE_TCP;
        }
        if ($permissions !== null) {
            $type &= ~self::TYPE_TCP;
            if (!$type) {
                throw new \RuntimeException("Permissions are not supported with TCP");
            }
            // Windows has ACLs instead of groups: only the owner-only modes have an equivalent
            if ($isWindows && $permissions & 0077) {
                throw new \RuntimeException("On Windows, permissions can only be given to the current user, such as 0600");
            }
        }

        $types = [];
        // On Windows, UNIX sockets are created with ext-sockets and have no path length limit (see listenUnixWindows)
        if ($type & self::TYPE_UNIX && ($isWindows || \strlen($uri) <= 104)) {
            $types []= self::TYPE_UNIX;
        }
        if ($type & self::TYPE_FIFO && $isLinux) {
            $types []= self::TYPE_FIFO;
        }
        if ($type & self::TYPE_TCP) {
            $types []= self::TYPE_TCP;
        }
        if (!$types && $isWindows) {
            throw new \RuntimeException("Cannot use FIFOs on windows");
        }

        $errors = [];
        foreach ($types as $type) {
            if ($type === self::TYPE_UNIX && $isWindows) {
                $error = $this->listenUnixWindows($permissions !== null);
                if ($error === null) {
                    break;
                }
                $errors[$type] = $error;
            } elseif ($type === self::TYPE_FIFO) {
                try {
                    if (!\posix_mkfifo($uri, $permissions ?? 0777)) {
                        $errors[$type] = "could not create the FIFO socket";
                        continue;
                    }
                } catch (\Throwable $e) {
                    $errors[$type] = "could not create the FIFO socket: $e";
                    continue;
                }
                $error = '';
                try {
                    // Open in r+w mode to prevent blocking if there is no reader
                    $this->server = \fopen($uri, 'r+') ?: null;
                } catch (\Throwable $e) {
                    $error = "$e";
                }
                if ($this->server) {
                    \stream_set_blocking($this->server, false);
                    break;
                }
                $errors[$type] = "could not connect to the FIFO socket: $error";
            } else {
                $listenUri = $type === self::TYPE_TCP ? "tcp://127.0.0.1:0" : "unix://".$uri;
                $errno = -1;
                $errstr = 'no error';
                // From the start, not with chmod() after it can be connected to
                $umask = $permissions === null || $type === self::TYPE_TCP ? null : \umask(~$permissions & 0777);
                try {
                    $this->server = \stream_socket_server($listenUri, $errno, $errstr, \STREAM_SERVER_BIND | \STREAM_SERVER_LISTEN) ?: null;
                } catch (\Throwable $e) {
                    $errstr = "exception: $e";
                } finally {
                    if ($umask !== null) {
                        \umask($umask);
                    }
                }
                if ($this->server) {
                    if ($type === self::TYPE_TCP) {
                        try {
                            $name = \stream_socket_get_name($this->server, false);
                            if ($name === false) {
                                throw new AssertionError('No address');
                            }
                            $pos = \strrpos($name, ":");
                            if ($pos === false) {
                                throw new AssertionError('No port');
                            }
                            $port = \substr($name, $pos + 1);
                            if (\file_put_contents($this->uri, "tcp://127.0.0.1:".$port) === false) {
                                $errors[$type] = 'could not create URI file';
                                $this->server = null;
                            }
                        } catch (\Throwable $e) {
                            $errors[$type] = "could not create URI file: $e";
                            $this->server = null;
                        }
                        if (!$this->server) {
                            continue;
                        }
                    }
                    break;
                }
                $errors[$type] = "(errno: $errno) $errstr";
            }
        }

        if (!$this->server) {
            throw new IpcServerException($errors);
        }

        /** @psalm-suppress UnsupportedPropertyReferenceUsage */
        $acceptor = &$this->acceptor;
        $listener = $this->listener;
        $this->watcher = EventLoop::onReadable($this->server, static function (string $watcher, $server) use (&$acceptor, $type, $listener, $serializer, $maxLength): void {
            if ($listener !== null) {
                // The listener is non-blocking: a spurious wakeup returns null
                if (!$client = acceptSocket($listener)) {
                    return;
                }
                $client = exportSocket($client);
                $channel = new ChannelledSocket(
                    new ReadableResourceStream($client),
                    new WritableResourceStream($client),
                    $serializer,
                    $maxLength,
                );
            } elseif ($type === self::TYPE_FIFO) {
                $length = \fread($server, 2);
                $length = $length !== false && \strlen($length) === 2 ? \unpack('v', $length) : false;
                if ($length === false || !$length[1]) {
                    return; // Could not accept, wrong length read
                }

                $prefix = \fread($server, $length[1]);
                if ($prefix === false || $prefix === '') {
                    return; // Could not accept, no prefix read
                }
                $sockets = [];

                foreach ([
                    $prefix.'1',
                    $prefix.'2',
                ] as $k => $socket) {
                    try {
                        $type = @\filetype($socket);
                    } catch (\Throwable) {
                        $type = false;
                    }
                    if ($type !== 'fifo') {
                        if ($k) {
                            \fclose($sockets[0]);
                        }
                        return; // Is not a FIFO
                    }

                    // Open in either read or write mode to send a close signal when done
                    $fifo = \fopen($socket, $k ? 'w' : 'r');
                    if (!$fifo) {
                        if ($k) {
                            \fclose($sockets[0]);
                        }
                        return; // Could not open fifo
                    }
                    $sockets[$k] = $fifo;
                }
                $channel = new ChannelledSocket(
                    new ReadableResourceStream($sockets[0]),
                    new WritableResourceStream($sockets[1]),
                    $serializer,
                    $maxLength,
                );
                async($channel->send(...), new ChannelInitAck);
            } else {
                // stream_socket_accept() emits E_WARNING on client accept failure, which error handlers may throw, @ or not.
                try {
                    $client = @\stream_socket_accept($server, 0); // Timeout of 0 to be non-blocking.
                } catch (\Throwable) {
                    $client = false;
                }
                if (!$client) {
                    return; // Accepting client failed.
                }
                $channel = new ChannelledSocket(
                    new ReadableResourceStream($client),
                    new WritableResourceStream($client),
                    $serializer,
                    $maxLength,
                );
            }

            $deferred = $acceptor;
            $acceptor = null;

            \assert($deferred !== null);

            $deferred->complete($channel);

            EventLoop::disable($watcher);
        });

        EventLoop::disable($this->watcher);
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * @throws PendingAcceptError If another accept request is pending.
     */
    public function accept(): ?ChannelledSocket
    {
        if ($this->acceptor) {
            throw new PendingAcceptError;
        }

        if (!$this->server) {
            return null; // Resolve with null when server is closed.
        }

        $this->acceptor = new DeferredFuture;
        EventLoop::enable($this->watcher);

        return $this->acceptor->getFuture()->await();
    }

    /**
     * Closes the server and stops accepting connections. Any socket clients accepted will not be closed.
     */
    public function close(): void
    {
        EventLoop::cancel($this->watcher);

        if ($this->acceptor) {
            $acceptor = $this->acceptor;
            $this->acceptor = null;
            $acceptor->complete();
        }

        if ($this->server) {
            $server = $this->server;
            $this->server = null;
            \fclose($server);
            $this->listener = null;
            try {
                @\unlink($this->uri);
            } catch (\Throwable) {
            }
            if ($this->socketPath !== null) {
                try {
                    @\unlink($this->socketPath);
                } catch (\Throwable) {
                }
            }
            if ($this->socketDirectory !== null) {
                try {
                    @\rmdir($this->socketDirectory);
                } catch (\Throwable) {
                }
            }
        }
    }

    /**
     * Listens on a UNIX socket on Windows (10 1803+).
     *
     * PHP streams don't support AF_UNIX on Windows, ext-sockets does: the listening socket is exported to a stream to
     * watch it with the event loop, and accepted connections are exported to streams.
     * Clients can't recognize a socket file on Windows, so like with TCP, the URI is a file with the endpoint.
     *
     * @param bool $private Whether only the current user can connect
     *
     * @return string|null The error, or null on success
     */
    private function listenUnixWindows(bool $private): ?string
    {
        if (!\extension_loaded('sockets')) {
            return 'the sockets extension is not loaded';
        }
        if ($private) {
            // The socket file gets the ACL of its directory when it's created
            $directory = $this->uri.'-'.\bin2hex(\random_bytes(8));
            if (\strlen($directory) > 105) {
                $directory = \sys_get_temp_dir().\DIRECTORY_SEPARATOR.'amp-ipc-'.\bin2hex(\random_bytes(10));
            }
            $error = self::createPrivateDirectory($directory);
            if ($error !== null) {
                return $error;
            }
            $this->socketDirectory = $directory;
            $path = $directory.\DIRECTORY_SEPARATOR.'s';
        } else {
            $path = $this->uri.'.sock';
            if (\strlen($path) > 107) { // sun_path is 108 bytes long
                $path = \sys_get_temp_dir().\DIRECTORY_SEPARATOR.'amp-ipc-'.\bin2hex(\random_bytes(10)).'.sock';
            }
        }
        try {
            @\unlink($path);
        } catch (\Throwable) {
        }
        try {
            $socket = \socket_create(\AF_UNIX, \SOCK_STREAM, 0);
        } catch (\Throwable $e) {
            return "could not create the UNIX socket: $e";
        }
        if (!$socket) {
            return 'could not create the UNIX socket: '.\socket_strerror(\socket_last_error());
        }
        try {
            if (!\socket_bind($socket, $path)
                || !\socket_listen($socket)
                || !\socket_set_nonblock($socket)
            ) {
                $error = 'could not listen on the UNIX socket: '.\socket_strerror(\socket_last_error($socket));
            } elseif (\file_put_contents($this->uri, 'unix://'.$path) === false) {
                $error = 'could not create URI file';
            } else {
                $this->server = exportSocket($socket);
                $this->listener = $socket;
                $this->socketPath = $path;
                return null;
            }
        } catch (\Throwable $e) {
            $error = "could not listen on the UNIX socket: $e";
        }
        \socket_close($socket);
        try {
            @\unlink($path);
        } catch (\Throwable) {
        }
        if ($this->socketDirectory !== null) {
            try {
                @\rmdir($this->socketDirectory);
            } catch (\Throwable) {
            }
            $this->socketDirectory = null;
        }
        return $error;
    }

    /**
     * Creates a directory whose files only the current user can access, on Windows.
     *
     * PHP's mkdir() can't set an ACL, and setting one after it would leave a moment where the directory has the ACL of
     * its parent: .NET creates the directory with its ACL.
     *
     * @return string|null The error, or null on success
     */
    private static function createPrivateDirectory(string $directory): ?string
    {
        // Not the one of PATH
        $system = \getenv('SystemRoot');
        if ($system === false || $system === '') {
            return 'SystemRoot is not set';
        }
        $script = \implode('; ', [
            '$ErrorActionPreference = "Stop"',
            '$user = [Security.Principal.WindowsIdentity]::GetCurrent().User',
            '$security = New-Object Security.AccessControl.DirectorySecurity',
            '$security.SetOwner($user)',
            '$security.SetAccessRuleProtection($true, $false)',
            '$security.AddAccessRule((New-Object Security.AccessControl.FileSystemAccessRule($user, "FullControl", '
                .'"ContainerInherit, ObjectInherit", "None", "Allow")))',
            '$created = [IO.Directory]::CreateDirectory($env:AMP_IPC_DIRECTORY, $security)',
            // CreateDirectory() also returns a directory that exists already
            'if ($created.GetAccessControl().GetOwner([Security.Principal.SecurityIdentifier]) -ne $user) '
                .'{ throw "The directory belongs to another user" }',
        ]);
        try {
            self::run(
                [$system.'\\System32\\WindowsPowerShell\\v1.0\\powershell.exe', '-NoProfile', '-NonInteractive', '-Command', $script],
                // Not in the command, where PowerShell would parse it
                \getenv() + ['AMP_IPC_DIRECTORY' => $directory],
            );
        } catch (\Throwable $e) {
            return "could not create a directory that only the current user can access: $e";
        }
        return null;
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $environment
     *
     * @return string The output
     */
    private static function run(array $command, array $environment): string
    {
        $process = Process::start(self::arguments($command), environment: $environment);
        // Both at once: the process can block on one while the other is read
        $errors = async(buffer(...), $process->getStderr());
        $output = buffer($process->getStdout());
        $errors = $errors->await();
        $code = $process->join();
        if ($code !== 0) {
            throw new \RuntimeException(\basename($command[0])." exited with $code: $output$errors");
        }
        return $output;
    }

    /**
     * Process::start() passes each element as one argument, and doesn't start a shell on Windows.
     *
     * @param list<string> $arguments
     *
     * @return list<string>
     *
     * @psalm-taint-escape shell
     */
    private static function arguments(array $arguments): array
    {
        return $arguments;
    }

    public function isClosed(): bool
    {
        return $this->server === null;
    }

    /**
     * References the accept watcher.
     *
     * @see EventLoop::reference()
     */
    final public function reference(): void
    {
        EventLoop::reference($this->watcher);
    }

    /**
     * Unreferences the accept watcher.
     *
     * @see EventLoop::unreference()
     */
    final public function unreference(): void
    {
        EventLoop::unreference($this->watcher);
    }

    /**
     * Get endpoint to which clients should connect.
     *
     */
    public function getUri(): string
    {
        return $this->uri;
    }
}
