# IPC

[![Continuous Integration](https://github.com/danog/ipc/actions/workflows/ci.yml/badge.svg)](https://github.com/danog/ipc/actions/workflows/ci.yml)
![License](https://img.shields.io/badge/license-MIT-blue.svg)

`danog/ipc` provides an async IPC server.

## Installation

```bash
composer require danog/ipc
```

## Transports

`IpcServer` picks the first transport that works (or the ones selected with the `TYPE_*` flags):

* UNIX sockets: on Windows (10 1803+) these require `ext-sockets`, since PHP streams don't support `AF_UNIX` there;
* FIFOs (Linux only);
* TCP on `127.0.0.1`, as a last resort: any local user can connect to it.

`connect()` takes the same URI as the server, whatever the transport: on Windows, and with TCP, the URI is a file
holding the endpoint.

## Security

Data is sent with `serialize()` by default, so each end can make the other create any object. Unless you trust the
processes that can connect, give both ends another serializer of
[`amphp/serialization`](https://github.com/amphp/serialization), limit who can connect, and how much they can send:

```php
$serializer = JsonSerializer::withAssociativeArrays();

$server = listen($uri, $serializer, maxLength: 1_000_000, permissions: 0600); // no TCP, only this user can connect
$client = connect($uri, serializer: $serializer, maxLength: 1_000_000);
```

Put the URI in a directory that other users can't write to: they could replace the endpoint there.

On Windows, `permissions` puts the socket in a new directory that only the current user can access, so it needs
`ext-sockets` and accepts only modes for the owner, such as `0600`.

## Example

Server:

```php
<?php declare(strict_types=1);

require 'vendor/autoload.php';

use Amp\Ipc\Sync\ChannelledSocket;

use function Amp\async;
use function Amp\Ipc\listen;

$clientHandler = function (ChannelledSocket $socket) {
    echo "Accepted connection".PHP_EOL;

    while ($payload = $socket->receive()) {
        echo "Received $payload".PHP_EOL;
        if ($payload === 'ping') {
            $socket->send('pong');
            $socket->disconnect();
        }
    }
    echo "Closed connection".PHP_EOL."==========".PHP_EOL;
};

$server = listen(sys_get_temp_dir().'/test');
while ($socket = $server->accept()) {
    async($clientHandler, $socket);
}
```

Client:

```php
<?php declare(strict_types=1);

require 'vendor/autoload.php';

use Amp\Ipc\Sync\ChannelledSocket;

use function Amp\async;
use function Amp\Ipc\connect;

$clientHandler = function (ChannelledSocket $socket) {
    echo "Created connection.".PHP_EOL;

    while ($payload = $socket->receive()) {
        echo "Received $payload".PHP_EOL;
    }
    echo "Closed connection".PHP_EOL;
};

$channel = connect(sys_get_temp_dir().'/test');

$thread = async($clientHandler, $channel);

$channel->send('ping');

$thread->await();
```

