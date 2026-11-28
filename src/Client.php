<?php

declare(strict_types=1);

namespace RLeroi\Debrid;

use InvalidArgumentException;
use RLeroi\Debrid\Clients\AllDebridClient;
use RLeroi\Debrid\Clients\ClientStrategy;
use RLeroi\Debrid\Clients\DebridLinkClient;
use RLeroi\Debrid\Clients\EasyDebridClient;
use RLeroi\Debrid\Clients\PremiumizeClient;
use RLeroi\Debrid\Clients\RealDebridClient;
use RLeroi\Debrid\Clients\TorBoxClient;
use RLeroi\Debrid\Dtos\DebridFileDto;
use RLeroi\Debrid\Exceptions\DebridException;

final class Client
{
    private ?ClientStrategy $client = null;
    private ?string $token = null;

    /** A custom strategy brings its own credentials. */
    private bool $requiresToken = true;

    public function setClientRealDebrid(?string $token = null): self
    {
        return $this->useProvider(RealDebridClient::class, $token);
    }

    public function setClientPremiumize(?string $token = null): self
    {
        return $this->useProvider(PremiumizeClient::class, $token);
    }

    public function setClientTorBox(?string $token = null): self
    {
        return $this->useProvider(TorBoxClient::class, $token);
    }

    public function setClientAllDebrid(?string $token = null): self
    {
        return $this->useProvider(AllDebridClient::class, $token);
    }

    public function setClientDebridLink(?string $token = null): self
    {
        return $this->useProvider(DebridLinkClient::class, $token);
    }

    public function setClientEasyDebrid(?string $token = null): self
    {
        return $this->useProvider(EasyDebridClient::class, $token);
    }

    /**
     * Use your own strategy, e.g. a provider client built with a custom HTTP client.
     */
    public function setClient(ClientStrategy $client): self
    {
        $this->client = $client;
        $this->requiresToken = false;

        return $this;
    }

    public function setToken(string $token): self
    {
        if ($token === '') {
            throw new InvalidArgumentException('Token cannot be empty');
        }

        $this->token = $token;
        $this->client?->setToken($token);

        return $this;
    }

    /**
     * Get all cached files from a torrent
     *
     * @param string $magnet The magnet link
     * @return list<DebridFileDto> Array of cached files
     * @throws DebridException
     */
    public function getCachedFiles(string $magnet): array
    {
        return $this->strategy()->getCachedFiles($magnet);
    }

    /**
     * Check if a specific file is cached in a torrent
     *
     * @param string $magnet The magnet link
     * @param string $path The file path
     * @return bool True if file is cached
     * @throws DebridException
     */
    public function isFileCached(string $magnet, string $path): bool
    {
        return $this->strategy()->isFileCached($magnet, $path);
    }

    /**
     * Add a magnet link to the debrid service
     *
     * @param string $magnet The magnet link
     * @return string The torrent ID
     * @throws DebridException
     */
    public function addMagnet(string $magnet): string
    {
        return $this->strategy()->addMagnet($magnet);
    }

    /**
     * Get download link for a specific file
     *
     * @param string $magnet The magnet link
     * @param string $path The file path
     * @return string The download link
     * @throws DebridException
     */
    public function getLink(string $magnet, string $path): string
    {
        return $this->strategy()->getLink($magnet, $path);
    }

    /**
     * @param class-string<ClientStrategy> $provider
     */
    private function useProvider(string $provider, ?string $token): self
    {
        if ($token !== null && $token !== '') {
            $this->token = $token;
        }

        $this->client = new $provider($this->token);
        $this->requiresToken = true;

        return $this;
    }

    private function strategy(): ClientStrategy
    {
        if ($this->client === null) {
            throw new InvalidArgumentException('No client provided');
        }

        if ($this->requiresToken && $this->token === null) {
            throw new InvalidArgumentException('No token provided');
        }

        return $this->client;
    }
}
