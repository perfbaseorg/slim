<?php

namespace Perfbase\Slim\Buffer;

/**
 * A failure of the buffer whose message is safe to log: it holds nothing of a
 * trace.
 */
class BufferException extends \RuntimeException
{
}
