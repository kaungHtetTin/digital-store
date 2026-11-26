<?php

namespace App\Services;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use LengthException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class ProviderResponseBuffer implements StreamInterface
{
    use StreamDecoratorTrait;

    protected StreamInterface $stream;

    private int $stored = 0;

    private bool $exceeded = false;

    private string $prefix = '';

    private ?int $httpStatus = null;

    private string $retryHeader = '';

    public function __construct(private readonly int $limit)
    {
        $this->stream = Utils::streamFor(Utils::tryFopen('php://temp/maxmemory:1048576', 'w+'));
    }

    public function inspectHeaders(ResponseInterface $response): void
    {
        $this->httpStatus = $response->getStatusCode();
        $this->retryHeader = substr($response->getHeaderLine('Retry-After'), 0, 200);
        $length = trim($response->getHeaderLine('Content-Length'));
        if ($length !== '' && ctype_digit($length)) {
            $digits = ltrim($length, '0');
            if (strlen($digits) > strlen((string) $this->limit) || (int) $digits > $this->limit) {
                $this->reject();
            }
        }
    }

    public function inspectTransfer(int $downloaded): void
    {
        if ($downloaded > $this->limit) {
            $this->reject();
        }
    }

    public function write(string $string): int
    {
        if (strlen($string) > $this->limit - $this->stored) {
            $this->reject();
        }
        $written = $this->stream->write($string);
        $this->stored += $written;
        if (strlen($this->prefix) < 1048576) {
            $this->prefix .= substr($string, 0, min($written, 1048576 - strlen($this->prefix)));
        }

        return $written;
    }

    public function hasExceeded(): bool
    {
        return $this->exceeded;
    }

    public function status(): ?int
    {
        return $this->httpStatus;
    }

    public function retryAfter(): string
    {
        return $this->retryHeader;
    }

    public function retainedPrefix(): string
    {
        return $this->prefix;
    }

    private function reject(): never
    {
        $this->exceeded = true;
        throw new LengthException('Supplier response exceeds the supported size.');
    }
}
