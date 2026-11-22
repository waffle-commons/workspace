<?php

declare(strict_types=1);

namespace WorkspaceTests\Fixture;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Waffle\Commons\Contracts\HttpClient\PromiseInterface;
use Waffle\Commons\Contracts\HttpClient\SettlingClientInterface;
use Waffle\Commons\Http\Factory\ResponseFactory;
use Waffle\Commons\Testing\Http\SettledPromise;

/**
 * Transport PSR-18 factice, sans réseau : enregistre chaque requête reçue et
 * répond 200. Il prend la place du client HTTP réel sous le décorateur
 * d'identifiants pour observer ce qui partirait vers le monolithe.
 */
final class RecordingSettlingClient implements ClientInterface, SettlingClientInterface
{
    /** @var list<RequestInterface> */
    public private(set) array $requests = [];

    #[\Override]
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;

        return new ResponseFactory()->createResponse(200);
    }

    #[\Override]
    public function sendRequests(array $requests): array
    {
        $responses = [];
        foreach ($requests as $key => $request) {
            $responses[$key] = $this->sendRequest($request);
        }

        return $responses;
    }

    #[\Override]
    public function settleRequests(array $requests): array
    {
        return $this->sendRequests($requests);
    }

    #[\Override]
    public function promise(RequestInterface $request): PromiseInterface
    {
        return SettledPromise::fulfilled($this->sendRequest($request));
    }
}
