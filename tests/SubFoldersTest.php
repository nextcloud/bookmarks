<?php

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Bookmarks\Tests;

use OCA\Bookmarks\Db;
use OCA\Bookmarks\Service\FolderService;
use OCA\Bookmarks\Service\TreeCacheManager;
use OCP\ICache;
use OCP\IUserManager;
use OCP\Share\IShare;

/**
 * TreeMapper::getSubFolders() loads the folder tree one level at a time when it isn't
 * cached. Every case here checks it against the walk it replaced (findChildren for each
 * folder, then the original folder of each shared folder), which stays the reference.
 */
class SubFoldersTest extends TestCase {
	private Db\TreeMapper $treeMapper;
	private Db\FolderMapper $folderMapper;
	private TreeCacheManager $treeCache;
	private IUserManager $userManager;

	protected function setUp(): void {
		parent::setUp();
		$this->cleanUp();
		$this->treeMapper = \OCP\Server::get(Db\TreeMapper::class);
		$this->folderMapper = \OCP\Server::get(Db\FolderMapper::class);
		$this->treeCache = \OCP\Server::get(TreeCacheManager::class);
		$this->userManager = \OCP\Server::get(IUserManager::class);
	}

	private function user(string $name): string {
		if (!$this->userManager->userExists($name)) {
			$this->userManager->createUser($name, 'password');
		}
		return $this->userManager->get($name)->getUID();
	}

	private function folder(string $userId, string $title, int $parentId): int {
		$folder = new Db\Folder();
		$folder->setTitle($title);
		$folder->setUserId($userId);
		$this->folderMapper->insert($folder);
		$this->treeMapper->move(Db\TreeMapper::TYPE_FOLDER, $folder->getId(), $parentId);
		return $folder->getId();
	}

	private function root(string $userId): int {
		return $this->folderMapper->findRootFolder($userId)->getId();
	}

	/**
	 * The recursive walk getSubFolders() did before, without the cache.
	 */
	private function reference(int $folderId, int $layers, bool $softDeleted): array {
		$folders = [];
		foreach ($this->treeMapper->findChildren(Db\TreeMapper::TYPE_FOLDER, $folderId, $softDeleted) as $folder) {
			$array = $folder->toArray();
			$array['userDisplayName'] = $this->userManager->get($array['userId'])->getDisplayName();
			$array['parent_folder'] = $folderId;
			if ($layers !== 0) {
				$array['children'] = $this->reference($folder->getId(), $layers - 1, $softDeleted);
			}
			$folders[] = $array;
		}
		foreach ($this->treeMapper->findChildren(Db\TreeMapper::TYPE_SHARE, $folderId, $softDeleted) as $sharedFolder) {
			$folder = $this->folderMapper->find($sharedFolder->getFolderId());
			$array = $sharedFolder->toArray();
			$array['id'] = $folder->getId();
			$array['userId'] = $folder->getUserId();
			$array['userDisplayName'] = $this->userManager->get($array['userId'])->getDisplayName();
			$array['parent_folder'] = $folderId;
			if ($layers !== 0) {
				$array['children'] = $this->reference($folder->getId(), $layers - 1, $softDeleted);
			}
			$folders[] = $array;
		}
		return $folders;
	}

	private function assertSameAsReference(int $folderId, int $layers, ?bool $softDeleted, string $message): array {
		$this->treeCache->invalidateAll();
		$actual = $this->treeMapper->getSubFolders($folderId, $layers, $softDeleted);
		$expected = $this->reference($folderId, $layers, $softDeleted ?? $this->treeMapper->isEntrySoftDeleted(Db\TreeMapper::TYPE_FOLDER, $folderId));
		$this->assertSame($expected, $actual, $message);
		return $actual;
	}

	/**
	 * @return array<string, array> title => titles below it ([] when the layer limit was reached)
	 */
	private function titles(array $folders): array {
		$titles = [];
		foreach ($folders as $folder) {
			$titles[$folder['title']] = isset($folder['children']) ? $this->titles($folder['children']) : [];
		}
		return $titles;
	}

	public function testTree(): void {
		$owner = $this->user('subfolders_owner');
		$recipient = $this->user('subfolders_recipient');
		$a = $this->folder($recipient, 'a', $this->root($recipient));
		$a1 = $this->folder($recipient, 'a1', $a);
		$this->folder($recipient, 'a11', $a1);
		$this->folder($recipient, 'a2', $a);
		$this->folder($recipient, 'b', $this->root($recipient));
		$trashed = $this->folder($recipient, 'trashed', $this->root($recipient));
		$this->folder($recipient, 'trashed1', $trashed);

		$shared = $this->folder($owner, 'shared', $this->root($owner));
		$this->folder($owner, 's11', $this->folder($owner, 's1', $shared));
		$gone = $this->folder($owner, 'gone', $this->root($owner));
		$this->folder($owner, 'gone1', $gone);
		$folderService = \OCP\Server::get(FolderService::class);
		$folderService->createShare($shared, $recipient, IShare::TYPE_USER, true, false);
		$folderService->createShare($gone, $recipient, IShare::TYPE_USER, true, false);

		$this->treeMapper->softDeleteEntry(Db\TreeMapper::TYPE_FOLDER, $trashed);
		// the owner trashes a shared folder: the recipient must not see it anywhere
		$this->treeMapper->softDeleteEntry(Db\TreeMapper::TYPE_FOLDER, $gone);

		$root = $this->root($recipient);
		$tree = $this->assertSameAsReference($root, -1, false, 'whole tree');
		$this->assertSame([
			'a' => ['a1' => ['a11' => []], 'a2' => []],
			'b' => [],
			'shared' => ['s1' => ['s11' => []]],
		], $this->titles($tree));
		$this->assertSame($tree, $this->assertSameAsReference($root, -1, null, 'whole tree, trash state looked up'));

		foreach ([0, 1, 2] as $layers) {
			$this->assertSameAsReference($root, $layers, false, "$layers layers");
		}
		$this->assertArrayNotHasKey('children', $this->assertSameAsReference($root, 0, false, 'no layers')[0]);

		// the trash bin lists the sub folders of each trashed folder
		$this->assertSame(['trashed1' => []], $this->titles($this->assertSameAsReference($trashed, -1, true, 'trashed folder')));
		$this->assertSame(['trashed' => ['trashed1' => []]], $this->titles($this->assertSameAsReference($root, -1, true, 'trashed below the root')));

		// the owner's own view of the shared folder
		$this->assertSame(['s1' => ['s11' => []]], $this->titles($this->assertSameAsReference($shared, -1, false, 'shared folder, owner')));
		$this->assertSame(['shared' => ['s1' => ['s11' => []]]], $this->titles($this->assertSameAsReference($this->root($owner), -1, false, "owner's tree")));
	}

	/**
	 * A complete tree is cached for the folder asked for and for every folder below it,
	 * as the recursive version did.
	 */
	public function testCachesEverySubtree(): void {
		$user = $this->user('subfolders_cache');
		$a = $this->folder($user, 'a', $this->root($user));
		$a1 = $this->folder($user, 'a1', $a);
		$this->folder($user, 'a11', $a1);

		$this->treeCache->invalidateAll();
		$this->treeMapper->getSubFolders($this->root($user), -1, false);
		foreach ([$this->root($user), $a, $a1] as $folderId) {
			$this->assertSame(
				$this->reference($folderId, -1, false),
				$this->treeCache->get(TreeCacheManager::CATEGORY_SUBFOLDERS, Db\TreeMapper::TYPE_FOLDER, $folderId),
				"cache of folder $folderId"
			);
		}

		// a layer limit means an incomplete tree: nothing is cached
		$this->treeCache->invalidateAll();
		$this->treeMapper->getSubFolders($this->root($user), 1, false);
		$this->assertNull($this->treeCache->get(TreeCacheManager::CATEGORY_SUBFOLDERS, Db\TreeMapper::TYPE_FOLDER, $this->root($user)));
	}

	/**
	 * Runs $callback and returns the ids of the folders whose sub folders it wrote to the cache.
	 *
	 * @return list<int>
	 */
	private function cacheWrites(callable $callback): array {
		$property = new \ReflectionProperty(TreeCacheManager::class, 'caches');
		$caches = $property->getValue($this->treeCache);
		$cache = $caches[TreeCacheManager::CATEGORY_SUBFOLDERS];
		$writes = [];
		$recorder = $this->createMock(ICache::class);
		$recorder->method('get')->willReturnCallback(fn ($key) => $cache->get($key));
		$recorder->method('set')->willReturnCallback(function ($key, $value, $ttl = 0) use ($cache, &$writes) {
			$writes[] = (int)substr($key, strlen(Db\TreeMapper::TYPE_FOLDER . ':'));
			return $cache->set($key, $value, $ttl);
		});
		$property->setValue($this->treeCache, [TreeCacheManager::CATEGORY_SUBFOLDERS => $recorder] + $caches);
		try {
			$callback();
		} finally {
			$property->setValue($this->treeCache, $caches);
		}
		return $writes;
	}

	/**
	 * After a change only the changed folder and the folders above it are missing from
	 * the cache: the other subtrees are taken from the cache, and nothing below them is
	 * loaded or written again.
	 */
	public function testReusesCachedSubtrees(): void {
		$user = $this->user('subfolders_reuse');
		$root = $this->root($user);
		$a = $this->folder($user, 'a', $root);
		$a1 = $this->folder($user, 'a1', $a);
		$b = $this->folder($user, 'b', $root);
		$b1 = $this->folder($user, 'b1', $b);

		$category = TreeCacheManager::CATEGORY_SUBFOLDERS;
		$type = Db\TreeMapper::TYPE_FOLDER;
		$this->treeCache->invalidateAll();
		$this->treeMapper->getSubFolders($root, -1, false);
		// mark b's cached subtree, and leave a gap below it that only a walk through b would fill
		$marked = $this->treeCache->get($category, $type, $b);
		$marked[0]['title'] = 'b1 from the cache';
		$this->treeCache->set($category, $type, $b, $marked);
		$this->treeCache->remove($type, $b1);

		\OCP\Server::get(FolderService::class)->updateSharedFolderOrFolder($user, $a1, 'a1 renamed');
		$this->assertNull($this->treeCache->get($category, $type, $root));

		$expected = ['a' => ['a1 renamed' => []], 'b' => ['b1 from the cache' => []]];
		// a layer limit reads the cache too, but writes nothing
		$tree = [];
		$load = function (int $layers) use (&$tree, $root): void {
			$tree = $this->treeMapper->getSubFolders($root, $layers, false);
		};
		$this->assertSame([], $this->cacheWrites(fn () => $load(1)));
		$this->assertSame($expected, $this->titles($tree));

		// only the changed folder and the folders above it are written
		$this->assertEqualsCanonicalizing([$a1, $a, $root], $this->cacheWrites(fn () => $load(-1)));
		$this->assertSame($expected, $this->titles($tree));
		$this->assertSame($tree, $this->treeCache->get($category, $type, $root));
		$this->assertSame($this->reference($a, -1, false), $this->treeCache->get($category, $type, $a));
		$this->assertSame($marked, $this->treeCache->get($category, $type, $b));
		$this->assertNull($this->treeCache->get($category, $type, $b1));

		// the trash has a cache of its own
		$this->treeMapper->softDeleteEntry($type, $b);
		$this->treeCache->set($category, $type, $b1, $marked);
		$this->assertSame(['b1' => []], $this->titles($this->treeMapper->getSubFolders($b, -1, true)));
	}

	/**
	 * The tree stays right when it's built from a partly cached one, for the owner of a
	 * shared folder and for its recipient.
	 */
	public function testChangesWithWarmCache(): void {
		$owner = $this->user('subfolders_owner');
		$recipient = $this->user('subfolders_recipient');
		$folderService = \OCP\Server::get(FolderService::class);
		$shared = $this->folder($owner, 'shared', $this->root($owner));
		$s1 = $this->folder($owner, 's1', $shared);
		$s11 = $this->folder($owner, 's11', $s1);
		$s2 = $this->folder($owner, 's2', $shared);
		$own = $this->folder($recipient, 'own', $this->root($recipient));
		$this->folder($recipient, 'own1', $own);
		$folderService->createShare($shared, $recipient, IShare::TYPE_USER, true, false);

		$assertTrees = function (array $sharedTitles, string $message) use ($owner, $recipient): void {
			foreach ([$owner => ['shared' => $sharedTitles], $recipient => ['own' => ['own1' => []], 'shared' => $sharedTitles]] as $user => $titles) {
				$tree = $this->treeMapper->getSubFolders($this->root($user), -1, false);
				$this->assertSame($this->reference($this->root($user), -1, false), $tree, "$message, $user");
				$this->assertSame($titles, $this->titles($tree), "$message, $user");
			}
		};
		$this->treeCache->invalidateAll();
		$assertTrees(['s1' => ['s11' => []], 's2' => []], 'cold');
		$folderService->updateSharedFolderOrFolder($owner, $s11, 's11 renamed');
		$assertTrees(['s1' => ['s11 renamed' => []], 's2' => []], 'renamed');
		$this->treeMapper->move(Db\TreeMapper::TYPE_FOLDER, $s11, $s2);
		$assertTrees(['s1' => [], 's2' => ['s11 renamed' => []]], 'moved');
		$this->folder($owner, 's12', $s1);
		$assertTrees(['s1' => ['s12' => []], 's2' => ['s11 renamed' => []]], 'added');
		$this->treeMapper->softDeleteEntry(Db\TreeMapper::TYPE_FOLDER, $s2);
		$assertTrees(['s1' => ['s12' => []]], 'trashed');
		$this->treeMapper->softUndeleteEntry(Db\TreeMapper::TYPE_FOLDER, $s2);
		$assertTrees(['s1' => ['s12' => []], 's2' => ['s11 renamed' => []]], 'restored');
	}

	/**
	 * More folders on one level than fit in one IN () list (1000).
	 */
	public function testWideLevel(): void {
		$user = $this->user('subfolders_wide');
		$a = $this->folder($user, 'a', $this->root($user));
		for ($i = 0; $i < 1001; $i++) {
			$this->folder($user, "leaf$i", $this->folder($user, "f$i", $a));
		}
		$tree = $this->assertSameAsReference($this->root($user), -1, false, 'wide level');
		$this->assertCount(1001, $tree[0]['children']);
		$this->assertSame('leaf1000', $tree[0]['children'][1000]['children'][0]['title']);
	}
}
