<?php

namespace Anvil\Platform\Scheduler;

/**
 * Whether something is listening on a port of the loopback address, which is how
 * the desktop scheduler knows the app's server is still there. A connection is
 * opened and closed at once; nothing is sent, so the server logs no request.
 */
final class LoopbackProbe
{
    public static function isListening(int $port, float $timeout = 1.0): bool
    {
        if ($port < 1 || $port > 65535) {
            return false;
        }

        $socket = @stream_socket_client('tcp://127.0.0.1:'.$port, $code, $message, $timeout);

        if ($socket === false) {
            return false;
        }

        fclose($socket);

        return true;
    }
}
