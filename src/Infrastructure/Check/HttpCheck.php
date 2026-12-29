<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Infrastructure\Check;

use Pierotto\Monitoring\Domain\Check\CheckInterface;
use Pierotto\Monitoring\Domain\Check\CheckResult;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class HttpCheck implements CheckInterface
{
    public function __construct(
        private string $name,
        private string $url,
        private int $expectedStatus,
        private float $timeout,
        private float $slowAfter,
        private HttpClientInterface $httpClient,
        private ResponseTimeLimit $responseTimeLimit,
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function check(): CheckResult
    {
        $start = \hrtime(true);

        try {
            $response = $this->httpClient->request('GET', $this->url, [
                // A redirect to a login or an error page must not pass for the page itself.
                'max_redirects' => 0,
                'timeout' => $this->timeout,
                'max_duration' => $this->timeout,
            ]);
            $status = $response->getStatusCode();
            $response->getContent(false);
        } catch (TransportExceptionInterface $e) {
            $this->responseTimeLimit->forget($this->name);

            return CheckResult::failed(\sprintf('No complete answer within %s s: %s', $this->timeout, $e->getMessage()));
        }

        $seconds = (\hrtime(true) - $start) / 1e9;

        if ($this->expectedStatus !== $status) {
            $this->responseTimeLimit->forget($this->name);

            return CheckResult::failed(\sprintf('Status %d instead of %d from %s', $status, $this->expectedStatus, $this->url));
        }

        return $this->responseTimeLimit->check($this->name, 'The page', $seconds, $this->slowAfter);
    }
}
