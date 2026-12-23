<?php

namespace OCA\Bookmarks\Tests;

use OCA\Bookmarks\Db;
use OCA\Bookmarks\Exception\AlreadyExistsError;
use OCA\Bookmarks\Exception\UrlParseError;
use OCA\Bookmarks\Exception\UserLimitExceededError;
use OCA\Bookmarks\QueryParameters;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\QueryException;
use OCP\IUserManager;

class FindTest extends TestCase {
	/**
	 * @var Db\BookmarkMapper
	 */
	private $bookmarkMapper;

	/**
	 * @var Db\TagMapper
	 */
	private $tagMapper;

	/**
	 * @var Db\FolderMapper
	 */
	private $folderMapper;

	/**
	 * @var Db\TreeMapper
	 */
	private $treeMapper;

	/**
	 * @var string
	 */
	private $userId;
	/**
	 * @var \OC\User\Manager
	 */
	private $userManager;
	/**
	 * @var string
	 */
	private $user;

	/**
	 * @throws MultipleObjectsReturnedException
	 * @throws QueryException
	 * @throws UrlParseError
	 * @throws AlreadyExistsError
	 * @throws UserLimitExceededError
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->cleanUp();

		$this->bookmarkMapper = \OCP\Server::get(Db\BookmarkMapper::class);
		$this->tagMapper = \OCP\Server::get(Db\TagMapper::class);
		$this->folderMapper = \OCP\Server::get(Db\FolderMapper::class);
		$this->treeMapper = \OCP\Server::get(Db\TreeMapper::class);

		$this->userManager = \OCP\Server::get(IUserManager::class);
		$this->user = 'test';
		if (!$this->userManager->userExists($this->user)) {
			$this->userManager->createUser($this->user, 'password');
		}
		$this->userId = $this->userManager->get($this->user)->getUID();
		$rootFolder = $this->folderMapper->findRootFolder($this->userId);

		foreach ($this->singleBookmarksProvider() as $bookmarkEntry) {
			$bookmarkEntry[1]->setUserId($this->userId);
			$bookmark = $this->bookmarkMapper->insertOrUpdate($bookmarkEntry[1]);
			$this->tagMapper->addTo($bookmarkEntry[0], $bookmark->getId());
			$this->treeMapper->addToFolders(Db\TreeMapper::TYPE_BOOKMARK, $bookmark->getId(), [$rootFolder->getId()]);
		}
	}

	public function testFindAll() {
		$params = new QueryParameters();
		$bookmarks = $this->bookmarkMapper->findAll($this->userId, $params->setSearch(['wikipedia']));
		$this->assertCount(1, $bookmarks);
	}

	public function testFindAllWithAnd() {
		$params = new QueryParameters();
		$bookmarks = $this->bookmarkMapper->findAll($this->userId, $params->setSearch(['wikipedia', 'nextcloud']));
		$this->assertCount(0, $bookmarks);

		$params = new QueryParameters();
		$bookmarks = $this->bookmarkMapper->findAll($this->userId, $params->setSearch(['.com']));
		$this->assertCount(3, $bookmarks);
	}

	public function testFindAllWithOr() {
		$params = new QueryParameters();
		$bookmarks = $this->bookmarkMapper->findAll($this->userId, $params->setSearch(['wikipedia', 'nextcloud'])->setConjunction(QueryParameters::CONJ_OR));
		$this->assertCount(3, $bookmarks);
	}

	public function testFindByTags() {
		$params = new QueryParameters();
		$bookmarks = $this->bookmarkMapper->findAll($this->userId, $params->setTags(['one', 'three']));
		$this->assertCount(1, $bookmarks);
	}

	public function testFindByTagsAndSearch() {
		$params = new QueryParameters();
		$bookmarks = $this->bookmarkMapper->findAll($this->userId, $params->setTags(['one'])->setSearch(['php']));
		$this->assertCount(1, $bookmarks);
	}

	/**
	 * @param array $bookmarks
	 * @return string[]
	 */
	private function urls(array $bookmarks): array {
		return array_map(static fn (Db\Bookmark $bookmark) => $bookmark->getUrl(), $bookmarks);
	}

	/**
	 * @return array{0: int, 1: int} The ids of a new folder and of the php.net bookmark, which is now also in that folder
	 */
	private function addPhpBookmarkToNewFolder(): array {
		$folder = new Db\Folder();
		$folder->setTitle('foo');
		$folder->setUserId($this->userId);
		$this->folderMapper->insert($folder);
		$this->treeMapper->move(Db\TreeMapper::TYPE_FOLDER, $folder->getId(), $this->folderMapper->findRootFolder($this->userId)->getId());
		$bookmarkId = $this->bookmarkMapper->findByUrl($this->userId, 'https://php.net/')->getId();
		$this->treeMapper->addToFolders(Db\TreeMapper::TYPE_BOOKMARK, $bookmarkId, [$folder->getId()]);
		return [$folder->getId(), $bookmarkId];
	}

	/**
	 * @dataProvider searchProvider
	 */
	public function testSearch(array $search, string $conjunction, array $expectedUrls) {
		$params = (new QueryParameters())->setSearch($search)->setConjunction($conjunction)->setSortBy('url');
		$this->assertSame($expectedUrls, $this->urls($this->bookmarkMapper->findAll($this->userId, $params)));
	}

	public static function searchProvider(): array {
		$github = 'https://github.com/nextcloud/bookmarks/projects/1';
		$wikipedia = 'https://de.wikipedia.org/wiki/%C3%9C';
		return [
			'part of a tag' => [['thre'], 'and', ['https://php.net/']],
			'tag in another case' => [['THREE'], 'and', ['https://php.net/']],
			'description' => [['engine'], 'and', ['https://google.com/']],
			'tag and url' => [['two', 'wikipedia'], 'and', [$wikipedia]],
			'two tags' => [['two', 'one'], 'and', [$wikipedia]],
			'tag and url of different bookmarks' => [['three', 'wikipedia'], 'and', []],
			'tag or url' => [['three', 'github'], 'or', [$github, 'https://php.net/']],
			'empty term next to another one' => [['', 'php'], 'and', ['https://php.net/']],
			'percent sign is not a wildcard' => [['%'], 'and', [$wikipedia]],
			'underscore is not a wildcard' => [['_'], 'and', []],
			'comma does not join two tags' => [['one,three'], 'and', []],
			'comma does not join two tags in the other order' => [['three,one'], 'and', []],
		];
	}

	public function testSearchFindsEveryTagOfABookmark() {
		// Joined, these are longer than MySQL's default group_concat_max_len of 1024 bytes
		$tags = array_map(static fn (string $end) => str_repeat('long', 30) . $end, range('a', 'j'));
		$this->tagMapper->addTo($tags, $this->bookmarkMapper->findByUrl($this->userId, 'https://php.net/')->getId());
		foreach ($tags as $tag) {
			$this->assertSame(['https://php.net/'], $this->urls($this->bookmarkMapper->findAll($this->userId, (new QueryParameters())->setSearch([$tag]))));
		}
	}

	public function testSearchReturnsAllTagsAndFolders() {
		[$folderId, $bookmarkId] = $this->addPhpBookmarkToNewFolder();
		$bookmarks = $this->bookmarkMapper->findAll($this->userId, (new QueryParameters())->setSearch(['three']));
		$this->assertCount(1, $bookmarks);
		$this->assertEquals($bookmarkId, $bookmarks[0]->getId());
		$this->assertEqualsCanonicalizing(['one', 'three'], $bookmarks[0]->toArray()['tags']);
		$this->assertEqualsCanonicalizing([$this->folderMapper->findRootFolder($this->userId)->getId(), $folderId], $bookmarks[0]->toArray()['folders']);
	}

	public function testSearchWithOtherFilters() {
		[$folderId, $bookmarkId] = $this->addPhpBookmarkToNewFolder();
		$find = fn (QueryParameters $params) => $this->urls($this->bookmarkMapper->findAll($this->userId, $params->setSortBy('url')));

		$this->assertSame(['https://php.net/'], $find((new QueryParameters())->setTags(['one'])->setFolder($folderId)->setSearch(['three', 'php'])));
		$this->assertSame([], $find((new QueryParameters())->setTags(['one'])->setFolder($folderId)->setSearch(['google'])));
		$this->assertSame(['https://php.net/'], $find((new QueryParameters())->setDuplicated(true)->setSearch(['one'])));
		$this->assertSame([], $find((new QueryParameters())->setDuplicated(true)->setSearch(['google'])));
		$this->assertSame(['https://github.com/nextcloud/bookmarks/projects/1'], $find((new QueryParameters())->setUntagged(true)->setSearch(['nextcloud'])));
		$this->assertSame([], $find((new QueryParameters())->setUntagged(true)->setSearch(['php'])));
		$this->assertSame(['https://nextcloud.com/'], $find((new QueryParameters())->setSearch(['.com'])->setLimit(2)->setOffset(2)));

		$this->treeMapper->softDeleteEntry(Db\TreeMapper::TYPE_BOOKMARK, $bookmarkId, $folderId);
		$this->treeMapper->softDeleteEntry(Db\TreeMapper::TYPE_BOOKMARK, $bookmarkId, $this->folderMapper->findRootFolder($this->userId)->getId());
		$this->assertSame([], $find((new QueryParameters())->setSearch(['three'])));
		$this->assertSame(['https://php.net/'], $find((new QueryParameters())->setSoftDeleted(true)->setSoftDeletedFolders(true)->setSearch(['three'])));
	}

	public function testSearchInPublicFolder() {
		[$folderId] = $this->addPhpBookmarkToNewFolder();
		$publicFolder = new Db\PublicFolder();
		$publicFolder->setDescription('');
		$publicFolder->setFolderId($folderId);
		\OCP\Server::get(Db\PublicFolderMapper::class)->insert($publicFolder);

		$this->assertSame(['https://php.net/'], $this->urls($this->bookmarkMapper->findAllInPublicFolder($publicFolder->getId(), (new QueryParameters())->setSearch(['three']))));
		$this->assertSame([], $this->urls($this->bookmarkMapper->findAllInPublicFolder($publicFolder->getId(), (new QueryParameters())->setSearch(['google']))));
	}

	public function testFindByFolderSortTitle() {
		$rootFolder = $this->folderMapper->findRootFolder($this->userId);
		$params = new QueryParameters();
		$bookmarks = $this->bookmarkMapper->findAll($this->userId,
			$params
				->setFolder($rootFolder->getId())
				->setSortBy('title')
				->setSoftDeleted(false)
				->setSoftDeletedFolders(false)
				->setConjunction('or')
				->setLimit(100)
				->setOffset(0)
				->setUntagged(false)
				->setTags([])
				->setSearch([])
		);
		$this->assertCount(5, $bookmarks);
	}

	/**
	 * @return array
	 */
	public function singleBookmarksProvider() {
		return array_map(function ($data) {
			return [$data[0], Db\Bookmark::fromArray($data[1])];
		}, [
			[['one'], ['url' => 'https://google.com/', 'title' => 'Google', 'description' => 'Search engine']],
			[['two'], ['url' => 'https://nextcloud.com/', 'title' => 'Nextcloud', 'description' => '']],
			[['three', 'one'], ['url' => 'https://php.net/', 'title' => '', 'description' => '']],
			[['two', 'four', 'one'], ['url' => 'https://de.wikipedia.org/wiki/%C3%9C', 'title' => '', 'description' => '']],
			[[],['url' => 'https://github.com/nextcloud/bookmarks/projects/1', 'title' => '', 'description' => '']],
		]);
	}
}
