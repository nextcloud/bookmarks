<?php

namespace OCA\Bookmarks\Tests;

use OCA\Bookmarks\Db\Bookmark;
use OCA\Bookmarks\Db\BookmarkMapper;
use OCA\Bookmarks\Service\BookmarkPreviewer;
use OCA\Bookmarks\Service\CrawlService;
use OCA\Bookmarks\Service\FaviconPreviewer;
use OCA\Bookmarks\Service\UserSettingsService;
use OCP\Files\IRootFolder;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\LocalServerException;
use OCP\IConfig;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

class CrawlServiceTest extends TestCase {
	/**
	 * @dataProvider localServerExceptionProvider
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('localServerExceptionProvider')]
	public function testAvailabilityOnLocalServerException(string $url, string $message, bool $expected): void {
		$client = $this->createMock(IClient::class);
		$client->method('get')->willThrowException(new LocalServerException($message));
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);
		$bookmarkMapper = $this->createMock(BookmarkMapper::class);
		$bookmarkMapper->expects(self::once())->method('update')->willReturnArgument(0);

		$crawler = new CrawlService(
			$bookmarkMapper,
			$this->createMock(BookmarkPreviewer::class),
			$this->createMock(FaviconPreviewer::class),
			$clientService,
			$this->createMock(IConfig::class),
			$this->createMock(IRootFolder::class),
			$this->createMock(IL10N::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(UserSettingsService::class),
		);
		$bookmark = Bookmark::fromArray(['url' => $url, 'title' => '', 'description' => '', 'userId' => 'test']);
		$bookmark->setAvailable(!$expected);

		$crawler->crawl($bookmark);

		self::assertSame($expected, $bookmark->getAvailable());
	}

	public static function localServerExceptionProvider(): array {
		return [
			'local IP' => ['http://192.168.1.10/', 'Host "192.168.1.10" violates local access rules', true],
			'host resolving to local IP' => ['http://nas.example.com/', 'Host "192.168.1.10" (nas.example.com:80) violates local access rules', true],
			'no DNS record' => ['http://gone.example.com/', 'No DNS record found for gone.example.com', false],
		];
	}
}
