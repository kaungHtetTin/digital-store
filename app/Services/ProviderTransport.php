<?php

namespace App\Services;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

class ProviderTransport
{
    private readonly Closure $handler;

    public function __construct(?callable $handler = null)
    {
        $this->handler = Closure::fromCallable($handler ?? Utils::chooseHandler());
    }

    public function bounded(ProviderResponseBuffer $buffer): Closure
    {
        $handler = $this->handler;

        return static function (RequestInterface $request, array $options) use ($handler, $buffer): PromiseInterface {
            $options['sink'] = $buffer;
            $options['on_headers'] = static function (ResponseInterface $response) use ($buffer): void {
                $buffer->inspectHeaders($response);
            };
            $options['progress'] = static function (int $total, int $downloaded, int $uploadTotal, int $uploaded) use ($buffer): void {
                $buffer->inspectTransfer($downloaded);
            };

            return $handler($request, $options);
        };
    }
}
