<?php

namespace Tests;

use App\Services\Fiscal\NfePhpGateway;
use RuntimeException;
use Throwable;

/**
 * Keeps the real layout validation and signing of the NFC-e but never talks to a SEFAZ.
 * Each network call takes the next scripted answer: an XML string, an exception, or a closure receiving the call argument.
 */
class FakeSefazGateway extends NfePhpGateway
{
    /** @var array<int, array{0: string, 1: string|null}> */
    public array $calls = [];

    /** @var array<string, array<int, string|Throwable|callable>> */
    public array $queue = [];

    public function respond(string $method, string|Throwable|callable $answer): static
    {
        $this->queue[$method][] = $answer;

        return $this;
    }

    public function count(string $method): int
    {
        return count(array_filter($this->calls, fn (array $call) => $call[0] === $method));
    }

    private function next(string $method, ?string $argument = null): string
    {
        $this->calls[] = [$method, $argument];
        $answer = array_shift($this->queue[$method]) ?? throw new RuntimeException('Chamada inesperada à SEFAZ: '.$method);
        if ($answer instanceof Throwable) {
            throw $answer;
        }

        return is_callable($answer) ? $answer($argument) : $answer;
    }

    public function status(): string
    {
        return $this->next('status');
    }

    public function send(string $signedXml, string $batchId): string
    {
        return $this->next('send', $signedXml);
    }

    public function consult(string $accessKey): string
    {
        return $this->next('consult', $accessKey);
    }

    public function cancel(string $accessKey, string $reason, string $protocol): string
    {
        return $this->next('cancel', $accessKey.'|'.$reason.'|'.$protocol);
    }
}
