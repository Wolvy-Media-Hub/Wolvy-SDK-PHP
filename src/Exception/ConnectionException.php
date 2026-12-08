<?php

namespace Wolvy\Exception;

/**
 * The request did not get an HTTP answer: DNS, TCP or TLS failed, or it timed out. Thrown after
 * the SDK's own retries are used up. A POST carried an Idempotency-Key, so retrying it yourself
 * with the same key is safe. A DELETE may have run unless wasNotSent() is true.
 */
class ConnectionException extends \RuntimeException implements WolvyException
{
    /** @var int */
    private $curlErrno;

    /** @var bool */
    private $notSent;

    /**
     * @param bool $notSent true only when the request certainly never left this machine (the host
     *                      name did not resolve, or no connection could be opened): the client
     *                      then retries it whatever the method. A transport of your own may pass
     *                      it too; leave it false when unsure.
     */
    public function __construct(string $message, int $curlErrno = 0, ?\Throwable $previous = null, bool $notSent = false)
    {
        parent::__construct($message, $curlErrno, $previous);
        $this->curlErrno = $curlErrno;
        $this->notSent = $notSent;
    }

    /**
     * True when the request certainly never reached the API (the host name did not resolve, or
     * no connection could be opened), so sending it again cannot run anything twice.
     */
    public function wasNotSent(): bool
    {
        return $this->notSent;
    }

    /** The cURL error number (0 when not from cURL). */
    public function getCurlErrno(): int
    {
        return $this->curlErrno;
    }

    /** True when the connection or the whole request ran out of time. */
    public function isTimeout(): bool
    {
        return $this->curlErrno === 28; // CURLE_OPERATION_TIMEDOUT
    }
}
