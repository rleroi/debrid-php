<?php

declare(strict_types=1);

namespace RLeroi\Debrid\Tests\Feature;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RLeroi\Debrid\Client;
use RLeroi\Debrid\Clients\AllDebridClient;
use RLeroi\Debrid\Clients\ClientStrategy;
use RLeroi\Debrid\Clients\DebridLinkClient;
use RLeroi\Debrid\Clients\EasyDebridClient;
use RLeroi\Debrid\Clients\PremiumizeClient;
use RLeroi\Debrid\Clients\RealDebridClient;
use RLeroi\Debrid\Clients\TorBoxClient;
use RLeroi\Debrid\Dtos\DebridFileDto;
use RLeroi\Debrid\Exceptions\DebridException;

final class ClientTest extends TestCase
{
    private const TOKEN = 'test_token_123';
    private const MAGNET = 'magnet:?xt=urn:btih:c9e15763f722f23e98a29decdfae341b98d53056';
    private const PATH = 'test/file.mp4';

    private Client $client;

    protected function setUp(): void
    {
        $this->client = new Client();
    }

    /**
     * @return array<string, array{string, class-string<ClientStrategy>}>
     */
    public static function providers(): array
    {
        return [
            'Real-Debrid' => ['setClientRealDebrid', RealDebridClient::class],
            'Premiumize' => ['setClientPremiumize', PremiumizeClient::class],
            'AllDebrid' => ['setClientAllDebrid', AllDebridClient::class],
            'TorBox' => ['setClientTorBox', TorBoxClient::class],
            'Debrid-Link' => ['setClientDebridLink', DebridLinkClient::class],
            'EasyDebrid' => ['setClientEasyDebrid', EasyDebridClient::class],
        ];
    }

    /**
     * @param class-string<ClientStrategy> $expected
     */
    #[DataProvider('providers')]
    public function testSetClientWithToken(string $setter, string $expected): void
    {
        $result = $this->client->{$setter}(self::TOKEN);

        $this->assertSame($this->client, $result);
        $this->assertInstanceOf($expected, $this->property('client'));
        $this->assertSame(self::TOKEN, $this->property('token'));
    }

    /**
     * @param class-string<ClientStrategy> $expected
     */
    #[DataProvider('providers')]
    public function testSetClientReusesTheTokenThatWasSetBefore(string $setter, string $expected): void
    {
        $result = $this->client->setToken(self::TOKEN)->{$setter}();

        $this->assertSame($this->client, $result);
        $this->assertInstanceOf($expected, $this->property('client'));
        $this->assertSame(self::TOKEN, $this->property('token'));
    }

    public function testSetToken(): void
    {
        $result = $this->client->setToken(self::TOKEN);

        $this->assertSame($this->client, $result);
        $this->assertSame(self::TOKEN, $this->property('token'));
    }

    public function testSetTokenUpdatesExistingClient(): void
    {
        $strategy = $this->createMock(ClientStrategy::class);
        $strategy->expects($this->once())->method('setToken')->with(self::TOKEN);

        $this->client->setClient($strategy)->setToken(self::TOKEN);

        $this->assertSame(self::TOKEN, $this->property('token'));
    }

    public function testSetTokenRejectsAnEmptyToken(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Token cannot be empty');

        $this->client->setToken('');
    }

    public function testMethodChaining(): void
    {
        $result = $this->client
            ->setToken(self::TOKEN)
            ->setClientRealDebrid()
            ->setToken('new_token');

        $this->assertSame($this->client, $result);
        $this->assertSame('new_token', $this->property('token'));
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function calls(): array
    {
        return [
            'getCachedFiles' => ['getCachedFiles', [self::MAGNET]],
            'isFileCached' => ['isFileCached', [self::MAGNET, self::PATH]],
            'addMagnet' => ['addMagnet', [self::MAGNET]],
            'getLink' => ['getLink', [self::MAGNET, self::PATH]],
        ];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('calls')]
    public function testThrowsExceptionWhenNoClient(string $method, array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No client provided');

        $this->client->{$method}(...$arguments);
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('calls')]
    public function testThrowsExceptionWhenNoToken(string $method, array $arguments): void
    {
        $this->client->setClientRealDebrid();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No token provided');

        $this->client->{$method}(...$arguments);
    }

    public function testGetCachedFiles(): void
    {
        $expectedFiles = [
            new DebridFileDto('test/file1.mp4', 1024, ['id' => '1']),
            new DebridFileDto('test/file2.mp4', 2048, ['id' => '2']),
        ];
        $this->strategy()->expects($this->once())
            ->method('getCachedFiles')
            ->with(self::MAGNET)
            ->willReturn($expectedFiles);

        $this->assertSame($expectedFiles, $this->client->getCachedFiles(self::MAGNET));
    }

    #[DataProvider('booleans')]
    public function testIsFileCached(bool $cached): void
    {
        $this->strategy()->expects($this->once())
            ->method('isFileCached')
            ->with(self::MAGNET, self::PATH)
            ->willReturn($cached);

        $this->assertSame($cached, $this->client->isFileCached(self::MAGNET, self::PATH));
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function booleans(): array
    {
        return ['cached' => [true], 'not cached' => [false]];
    }

    public function testAddMagnet(): void
    {
        $this->strategy()->expects($this->once())
            ->method('addMagnet')
            ->with(self::MAGNET)
            ->willReturn('torrent_123');

        $this->assertSame('torrent_123', $this->client->addMagnet(self::MAGNET));
    }

    public function testGetLink(): void
    {
        $this->strategy()->expects($this->once())
            ->method('getLink')
            ->with(self::MAGNET, self::PATH)
            ->willReturn('https://example.com/download/test_file.mp4');

        $this->assertSame(
            'https://example.com/download/test_file.mp4',
            $this->client->getLink(self::MAGNET, self::PATH),
        );
    }

    public function testACustomClientBringsItsOwnToken(): void
    {
        $this->strategy()->method('addMagnet')->willReturn('torrent_123');

        $this->assertNull($this->property('token'));
        $this->assertSame('torrent_123', $this->client->addMagnet(self::MAGNET));
    }

    public function testDebridExceptionPropagation(): void
    {
        $this->strategy()->expects($this->once())
            ->method('getCachedFiles')
            ->with(self::MAGNET)
            ->willThrowException(new DebridException('API Error'));

        $this->expectException(DebridException::class);
        $this->expectExceptionMessage('API Error');

        $this->client->getCachedFiles(self::MAGNET);
    }

    /**
     * Put a mocked strategy behind the facade.
     */
    private function strategy(): ClientStrategy&MockObject
    {
        $strategy = $this->createMock(ClientStrategy::class);
        $this->client->setClient($strategy);

        return $strategy;
    }

    private function property(string $name): mixed
    {
        return (new ReflectionProperty($this->client, $name))->getValue($this->client);
    }
}
