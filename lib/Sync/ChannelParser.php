<?php declare(strict_types=1);

namespace Amp\Ipc\Sync;

use Amp\Parser\Parser;
use Amp\Serialization\Serializer;

final class ChannelParser extends Parser
{
    const HEADER_LENGTH = 5;

    /** The prefixes of packets: data, or a message of the channel itself, which has no data */
    private const DATA = 0;
    private const CLOSE = 1;
    private const INIT_ACK = 2;

    /**
     * @param callable(mixed $data) $callback Callback invoked when data is parsed.
     * @param ?Serializer $serializer Null to use serialize(), which lets the other end create any object
     * @param int $maxLength The longest packet to accept in bytes, 0 for no limit
     */
    public function __construct(callable $callback, private readonly ?Serializer $serializer = null, int $maxLength = 0)
    {
        parent::__construct(self::parser($callback, $serializer, $maxLength));
    }

    /**
     * @param mixed $data Data to encode to send over a channel.
     *
     * @return string Encoded data that can be parsed by this class.
     *
     * @throws \Amp\Ipc\Sync\SerializationException
     */
    public function encode($data): string
    {
        // without a serializer, they are sent like other objects, as previous versions expect
        if ($this->serializer !== null) {
            if ($data instanceof ChannelCloseReq) {
                return \pack("CL", self::CLOSE, 0);
            }
            if ($data instanceof ChannelInitAck) {
                return \pack("CL", self::INIT_ACK, 0);
            }
        }

        try {
            $data = $this->serializer === null ? \serialize($data) : $this->serializer->serialize($data);
        } catch (\Throwable $exception) {
            throw new SerializationException(
                "The given data cannot be sent because it is not serializable.",
                0,
                $exception
            );
        }

        return \pack("CL", self::DATA, \strlen($data)) . $data;
    }

    /**
     * @throws \Amp\Ipc\Sync\ChannelException
     * @throws \Amp\Ipc\Sync\SerializationException
     */
    private static function parser(callable $push, ?Serializer $serializer, int $maxLength): \Generator
    {
        while (true) {
            /** @var string */
            $header = yield self::HEADER_LENGTH;
            $data = \unpack("Cprefix/Llength", $header);

            if ($data !== false && $data["length"] === 0) {
                if ($data["prefix"] === self::CLOSE) {
                    $push(new ChannelCloseReq);
                    continue;
                }
                if ($data["prefix"] === self::INIT_ACK) {
                    $push(new ChannelInitAck);
                    continue;
                }
            }

            if ($data === false || $data["prefix"] !== self::DATA) {
                $data = $header . yield;

                throw new ChannelException("Invalid packet received: " . self::encodeUnprintableChars($data));
            }

            if ($maxLength > 0 && $data["length"] > $maxLength) {
                throw new ChannelException(
                    "Received a packet of {$data["length"]} bytes, the maximum is $maxLength bytes"
                );
            }

            $data = $data["length"] === 0 ? '' : yield $data["length"];

            // Attempt to unserialize the received data.
            try {
                if ($serializer !== null) {
                    $result = $serializer->unserialize($data);
                } else {
                    $result = \unserialize($data);

                    if ($result === false && $data !== \serialize(false)) {
                        throw new ChannelException("Received invalid data: " . self::encodeUnprintableChars($data));
                    }
                }
            } catch (\Throwable $exception) {
                throw new SerializationException("Exception thrown when unserializing data", 0, $exception);
            }

            $push($result);
        }
    }

    /**
     * @param string $data Binary data.
     *
     * @return string Unprintable characters encoded as \x##.
     */
    private static function encodeUnprintableChars(string $data): string
    {
        return \preg_replace_callback("/[^\x20-\x7e]/", function (array $matches) {
            return "\\x" . \dechex(\ord($matches[0]));
        }, $data) ?? \bin2hex($data);
    }
}
