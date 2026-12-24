<?php

/*
 * Copyright (c) 2020-2024. The Nextcloud Bookmarks contributors.
 *
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */

namespace OCA\Bookmarks\Db;

use OCA\Bookmarks\Events\BeforeDeleteEvent;
use OCA\Bookmarks\Events\InsertEvent;
use OCA\Bookmarks\Events\ManipulateEvent;
use OCA\Bookmarks\Exception\AlreadyExistsError;
use OCA\Bookmarks\Exception\UrlParseError;
use OCA\Bookmarks\Exception\UserLimitExceededError;
use OCA\Bookmarks\QueryParameters;
use OCA\Bookmarks\Service\UrlNormalizer;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\QueryBuilder\IQueryFunction;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IDBConnection;
use PDO;
use function call_user_func;

/**
 * Class BookmarkMapper
 *
 * @package OCA\Bookmarks\Db
 * @template-extends QBMapper<Bookmark>
 */
class BookmarkMapper extends QBMapper {
	/** @var IConfig */
	private $config;

	/** @var IEventDispatcher */
	private $eventDispatcher;

	/** @var UrlNormalizer */
	private $urlNormalizer;
	/**
	 * @var int
	 */
	private $limit;

	/**
	 * @var PublicFolderMapper
	 */
	private $publicMapper;

	/**
	 * @var IQueryBuilder
	 */
	private $deleteTagsQuery;
	/**
	 * @var IQueryBuilder
	 */
	private $findByUrlQuery;
	/**
	 * @var ITimeFactory
	 */
	private $time;
	/**
	 * @var FolderMapper
	 */
	private $folderMapper;
	/**
	 * @var ShareMapper
	 */
	private $shareMapper;

	/** @var array<string,int> */
	private array $userBookmarkCount = [];

	/**
	 * BookmarkMapper constructor.
	 *
	 * @param IDBConnection $db
	 * @param IEventDispatcher $eventDispatcher
	 * @param UrlNormalizer $urlNormalizer
	 * @param IConfig $config
	 * @param PublicFolderMapper $publicMapper
	 * @param ITimeFactory $timeFactory
	 * @param FolderMapper $folderMapper
	 * @param ShareMapper $shareMapper
	 */
	public function __construct(IDBConnection $db, IEventDispatcher $eventDispatcher, UrlNormalizer $urlNormalizer, IConfig $config, PublicFolderMapper $publicMapper, ITimeFactory $timeFactory, \OCA\Bookmarks\Db\FolderMapper $folderMapper, \OCA\Bookmarks\Db\ShareMapper $shareMapper) {
		parent::__construct($db, 'bookmarks', Bookmark::class);
		$this->eventDispatcher = $eventDispatcher;
		$this->urlNormalizer = $urlNormalizer;
		$this->config = $config;
		$this->limit = (int)$config->getAppValue('bookmarks', 'performance.maxBookmarksperAccount', '0');
		$this->publicMapper = $publicMapper;

		$this->deleteTagsQuery = $this->getDeleteTagsQuery();
		$this->findByUrlQuery = $this->getFindByUrlQuery();
		$this->time = $timeFactory;
		$this->folderMapper = $folderMapper;
		$this->shareMapper = $shareMapper;
	}

	protected function getFindByUrlQuery(): IQueryBuilder {
		$qb = $this->db->getQueryBuilder();
		$qb
			->select('*')
			->from('bookmarks')
			->where($qb->expr()->eq('user_id', $qb->createParameter('user_id')))
			->andWhere($qb->expr()->eq('url_hash', $qb->createParameter('url_hash')))
			->andWhere($qb->expr()->eq('url', $qb->createParameter('url')));
		return $qb;
	}

	protected function getDeleteTagsQuery(): IQueryBuilder {
		$qb = $this->db->getQueryBuilder();
		$qb
			->delete('bookmarks_tags')
			->where($qb->expr()->eq('bookmark_id', $qb->createParameter('id')));
		return $qb;
	}

	/**
	 * @param $userId
	 * @param $url
	 * @return Bookmark
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 */
	public function findByUrl($userId, $url): Bookmark {
		$qb = $this->findByUrlQuery;
		$qb->setParameters([
			'user_id' => $userId,
			'url' => $url,
			'url_hash' => hash('xxh128', $url),
		]);
		return $this->findEntity($qb);
	}

	/**
	 * Like findByUrl(), but with the bookmark's tags and its folders outside the trash,
	 * as findAll() returns them. Still one lookup through the user_id + url_hash index.
	 *
	 * @param string $userId
	 * @param string $url normalized URL
	 * @return BookmarkWithTagsAndParent
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function findByUrlWithTagsAndFolders(string $userId, string $url): BookmarkWithTagsAndParent {
		$qb = $this->db->getQueryBuilder();
		$bookmarkCols = array_map(static function ($c) {
			return 'b.' . $c;
		}, Bookmark::$columns);
		$qb->select($bookmarkCols);
		$qb->groupBy($bookmarkCols);
		$this->_selectFolders($qb, false);
		$this->_selectTags($qb);
		$qb->automaticTablePrefix(false);
		$qb
			->from('*PREFIX*bookmarks', 'b')
			->where($qb->expr()->eq('b.user_id', $qb->createPositionalParameter($userId)))
			->andWhere($qb->expr()->eq('b.url_hash', $qb->createPositionalParameter(hash('xxh128', $url))))
			->andWhere($qb->expr()->eq('b.url', $qb->createPositionalParameter($url)));
		$bookmark = $this->findEntity($qb);
		if (!($bookmark instanceof BookmarkWithTagsAndParent)) {
			throw new \LogicException('Expected the bookmark with its tags and folders');
		}
		return $bookmark;
	}

	/**
	 * @param string $userId
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function deleteAll(string $userId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->select('b.id')
			->from('bookmarks', 'b')
			->where($qb->expr()->eq('b.user_id', $qb->createPositionalParameter($userId)));
		$result = $qb->executeQuery();
		while ($bookmark = $result->fetchOne()) {
			$bm = $this->find($bookmark);
			$this->delete($bm);
		}
		if (isset($this->userBookmarkCount[$userId])) {
			$this->userBookmarkCount[$userId] = 0;
		}
		$result->closeCursor();
	}

	/**
	 * Magic to use BookmarkWithTags if possible
	 * @param array $row
	 * @return Bookmark
	 */
	protected function mapRowToEntity(array $row): Bookmark {
		$hasTags = false;
		foreach (array_keys($row) as $field) {
			if (preg_match('#.*tag|folder.*#i', $field, $matches) === 1) { // 1 means it matches, 0 means it doesn't.
				$hasTags = true;
				break;
			}
		}
		if ($hasTags !== false) {
			return BookmarkWithTagsAndParent::fromRow($row);
		}
		return call_user_func($this->entityClass . '::fromRow', $row);
	}

	/**
	 * Find a specific bookmark by Id
	 *
	 * @param int $id
	 * @return Bookmark
	 * @throws DoesNotExistException if not found
	 * @throws MultipleObjectsReturnedException if more than one result
	 */
	public function find(int $id): Bookmark {
		$qb = $this->db->getQueryBuilder();
		$qb
			->select(Bookmark::$columns)
			->from('bookmarks')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));

		return $this->findEntity($qb);
	}

	/**
	 * @param string $userId
	 * @param QueryParameters $queryParams
	 * @param bool $withGroupBy
	 * @return Bookmark[]
	 *
	 * @throws Exception
	 * @throws UrlParseError
	 */
	public function findAll(string $userId, QueryParameters $queryParams, bool $withGroupBy = true): array {
		$rootFolder = $this->folderMapper->findRootFolder($userId);
		// gives us all bookmarks in this folder, recursively
		[$cte, $params, $paramTypes] = $this->generateCTE($rootFolder->getId(), $queryParams->getSoftDeletedFolders());

		$qb = $this->db->getQueryBuilder();
		$bookmark_cols = array_map(static function ($c) {
			return 'b.' . $c;
		}, Bookmark::$columns);

		$qb->select($bookmark_cols);
		$qb->groupBy($bookmark_cols);

		if ($withGroupBy) {
			$this->_selectFolders($qb, $queryParams->getSoftDeleted());
			$this->_selectTags($qb);
		}
		$qb->automaticTablePrefix(false);

		$qb
			->from('*PREFIX*bookmarks', 'b')
			->innerJoin('b', 'folder_tree', 'tree', 'tree.item_id = b.id AND tree.type = ' . $qb->createPositionalParameter(TreeMapper::TYPE_BOOKMARK)
				. ($queryParams->getSoftDeleted() ? ' AND tree.soft_deleted_at is NOT NULL' : ' AND tree.soft_deleted_at is NULL'));

		$this->_filterUrl($qb, $queryParams);
		$this->_filterArchived($qb, $queryParams);
		$this->_filterUnavailable($qb, $queryParams);
		$this->_filterDuplicated($qb, $queryParams);
		$this->_filterFolder($qb, $queryParams);
		$this->_filterTags($qb, $queryParams);
		$this->_filterUntagged($qb, $queryParams);
		$this->_filterSearch($qb, $queryParams);
		$this->_sortAndPaginate($qb, $queryParams);

		$finalQuery = $cte . ' ' . $qb->getSQL();

		$params = array_merge($params, $qb->getParameters());
		$paramTypes = array_merge($paramTypes, $qb->getParameterTypes());
		return $this->findEntitiesWithRawQuery($finalQuery, $params, $paramTypes);
	}

	/**
	 * @throws \OCP\DB\Exception
	 */
	protected function findEntitiesWithRawQuery(string $query, array $params, array $types) {
		$cursor = $this->db->executeQuery($query, $params, $types);

		$entities = [];

		while ($row = $cursor->fetch()) {
			$entities[] = $this->mapRowToEntity($row);
		}

		$cursor->closeCursor();

		return $entities;
	}

	/**
	 * @throws \OCP\DB\Exception
	 */
	protected function getIteratorWithRawQuery(string $query, array $params, array $types): \Generator {
		$cursor = $this->db->executeQuery($query, $params, $types);

		while ($row = $cursor->fetch()) {
			yield $this->mapRowToEntity($row);
		}

		$cursor->closeCursor();
	}

	/**
	 * Common table expression that lists all items in a given folder, recursively.
	 * Public so other mappers (e.g. TagMapper) can reuse the same tree-traversal
	 * logic and stay consistent with how visibility is computed for bookmarks.
	 *
	 * @param int $folderId
	 * @return array
	 */
	public function generateCTE(int $folderId, bool $withSoftDeleted) : array {
		// The base case of the recursion is just the folder we're given
		$baseCase = $this->db->getQueryBuilder();
		$baseCase
			->selectAlias($baseCase->createFunction($this->getDbType() === 'mysql'? 'cast(' . $baseCase->createPositionalParameter($folderId, IQueryBuilder::PARAM_INT) . ' as UNSIGNED)' : 'cast(' . $baseCase->createPositionalParameter($folderId, IQueryBuilder::PARAM_INT) . ' as BIGINT)'), 'item_id')
			->selectAlias($baseCase->createFunction($this->getDbType() === 'mysql'? 'cast(0 as UNSIGNED)' : 'cast(0 as BIGINT)'), 'parent_folder')
			->selectAlias($baseCase->createFunction($this->getDbType() === 'mysql'? 'cast(' . $baseCase->createPositionalParameter(TreeMapper::TYPE_FOLDER) . ' as CHAR(20))' : 'cast(' . $baseCase->createPositionalParameter(TreeMapper::TYPE_FOLDER) . ' as TEXT)'), 'type')
			->selectAlias($baseCase->createFunction($this->getDbType() === 'mysql'? 'cast(0 as UNSIGNED)' : 'cast(0 as BIGINT)'), 'idx')
			->selectAlias($baseCase->createFunction($this->getDbType() === 'mysql'? 'cast(NULL as DATETIME)' : 'cast(NULL as timestamp)'), 'soft_deleted_at');

		// The first recursive case lists all children of folders we've already found
		$recursiveCase = $this->db->getQueryBuilder();
		$recursiveCase->automaticTablePrefix(false);
		$recursiveCase
			->selectAlias('tr.id', 'item_id')
			->selectAlias('tr.parent_folder', 'parent_folder')
			->selectAlias('tr.type', 'type')
			->selectAlias('tr.index', 'idx')
			->selectAlias('tr.soft_deleted_at', 'soft_deleted_at')
			->from('*PREFIX*bookmarks_tree', 'tr')
			->join('tr', $this->getDbType() === 'mysql'? 'folder_tree' : 'inner_folder_tree', 'e', 'e.item_id = tr.parent_folder AND e.type = ' . $recursiveCase->createPositionalParameter(TreeMapper::TYPE_FOLDER) . (!$withSoftDeleted ? ' AND e.soft_deleted_at is NULL' : ''));

		// The second recursive case lists all children of shared folders we've already found.
		// We also require the share's underlying original folder to not be soft-deleted by its
		// owner: when the sharer trashes the original folder, sharees must not see anything
		// inside it — not even in their own trash bin.
		$recursiveCaseShares = $this->db->getQueryBuilder();
		$recursiveCaseShares->automaticTablePrefix(false);
		$recursiveCaseShares
			->selectAlias('s.folder_id', 'item_id')
			->addSelect('e.parent_folder')
			->selectAlias($recursiveCaseShares->createFunction($recursiveCaseShares->createPositionalParameter(TreeMapper::TYPE_FOLDER)), 'type')
			->selectAlias('e.idx', 'idx')
			->selectAlias('e.soft_deleted_at', 'soft_deleted_at')
			->from(($this->getDbType() === 'mysql'? 'folder_tree' : 'second_folder_tree'), 'e')
			->join('e', '*PREFIX*bookmarks_shared_folders', 's', 's.id = e.item_id AND e.type = ' . $recursiveCaseShares->createPositionalParameter(TreeMapper::TYPE_SHARE) . (!$withSoftDeleted ? ' AND e.soft_deleted_at is NULL' : ''))
			->join('s', '*PREFIX*bookmarks_tree', 'sof', 'sof.id = s.folder_id AND sof.type = ' . $recursiveCaseShares->createPositionalParameter(TreeMapper::TYPE_FOLDER) . ' AND sof.soft_deleted_at is NULL');

		if ($this->getDbType() === 'mysql') {
			// For mysql we can just throw these three queries together in a CTE
			$withRecursiveQuery = 'WITH RECURSIVE folder_tree(item_id, parent_folder, type, idx, soft_deleted_at) AS ( '
				. $baseCase->getSQL() . ' UNION ALL ' . $recursiveCase->getSQL()
				. ' UNION ALL ' . $recursiveCaseShares->getSQL() . ')';
		} else {
			// Postgres loves us dearly and doesn't allow two recursive references in one CTE, aaah.
			// So we nest them:

			$secondBaseCase = $this->db->getQueryBuilder();
			$secondBaseCase->automaticTablePrefix(false);
			$secondBaseCase
				->select('item_id', 'parent_folder', 'type', 'idx', 'soft_deleted_at')
				->from('inner_folder_tree');

			$thirdBaseCase = $this->db->getQueryBuilder();
			$thirdBaseCase->automaticTablePrefix(false);
			$thirdBaseCase
				->select('item_id', 'parent_folder', 'type', 'idx', 'soft_deleted_at')
				->from('second_folder_tree');

			$secondRecursiveCase = $this->db->getQueryBuilder();
			$secondRecursiveCase->automaticTablePrefix(false);
			$secondRecursiveCase
				->selectAlias('tr.id', 'item_id')
				->selectAlias('tr.parent_folder', 'parent_folder')
				->selectAlias('tr.type', 'type')
				->selectAlias('tr.index', 'idx')
				->selectAlias('tr.soft_deleted_at', 'soft_deleted_at')
				->from('*PREFIX*bookmarks_tree', 'tr')
				->join('tr', 'folder_tree', 'e', 'e.item_id = tr.parent_folder AND e.type = ' . $secondRecursiveCase->createPositionalParameter(TreeMapper::TYPE_FOLDER) . (!$withSoftDeleted ? ' AND e.soft_deleted_at is NULL' : ''));

			// First the base case together with the normal recursive case
			// Then the second helper base case together with the recursive shares case
			// then we need another instance of the first recursive case, duplicated here as secondRecursive case
			// to recurse into child folders of shared folders
			// Note: This doesn't cover cases where a shared folder is inside a shared folder.
			// The last step starts from every folder found so far, not only from the shared ones. UNION drops the rows it
			// finds again; with UNION ALL a bookmark would be listed once more for each folder above it.
			$withRecursiveQuery = 'WITH RECURSIVE folder_tree(item_id, parent_folder, type, idx, soft_deleted_at) AS ( '
				. 'WITH RECURSIVE second_folder_tree(item_id, parent_folder, type, idx, soft_deleted_at) AS ('
				. 'WITH RECURSIVE inner_folder_tree(item_id, parent_folder, type, idx, soft_deleted_at) AS ( '
				. $baseCase->getSQL() . ' UNION ALL ' . $recursiveCase->getSQL() . ')'
				. ' ' . $secondBaseCase->getSQL() . ' UNION ALL ' . $recursiveCaseShares->getSQL() . ')'
				. ' ' . $thirdBaseCase->getSQL() . ' UNION ' . $secondRecursiveCase->getSQL() . ')';
		}

		// Now we need to concatenate the params of all these queries for downstream assembly of the greater query
		if ($this->getDbType() === 'mysql') {
			$params = array_merge($baseCase->getParameters(), $recursiveCase->getParameters(), $recursiveCaseShares->getParameters());
			$paramTypes = array_merge($baseCase->getParameterTypes(), $recursiveCase->getParameterTypes(), $recursiveCaseShares->getParameterTypes());
		} else {
			$params = array_merge($baseCase->getParameters(), $recursiveCase->getParameters(), $secondBaseCase->getParameters(), $recursiveCaseShares->getParameters(), $thirdBaseCase->getParameters(), $secondRecursiveCase->getParameters());
			$paramTypes = array_merge($baseCase->getParameterTypes(), $recursiveCase->getParameterTypes(), $secondBaseCase->getParameterTypes(), $recursiveCaseShares->getParameterTypes(), $thirdBaseCase->getParameterTypes(), $secondRecursiveCase->getParameterTypes());
		}

		return [$withRecursiveQuery, $params, $paramTypes];
	}

	private function _sortAndPaginate(IQueryBuilder $qb, QueryParameters $params): void {
		$sqlSortColumn = $params->getSortBy('lastmodified', $this->getSortByColumns());

		if ($sqlSortColumn === 'title') {
			$qb->addOrderBy($qb->createFunction('UPPER(`b`.`title`)'), 'ASC');
		} elseif ($sqlSortColumn === 'index') {
			$qb->addOrderBy('tree.idx', 'ASC');
			$qb->addGroupBy('tree.idx');
		} elseif ($sqlSortColumn === 'url') {
			$qb->addOrderBy('b.url', 'ASC');
		} else {
			$qb->addOrderBy('b.' . $sqlSortColumn, 'DESC');
		}
		// Always sort by id additionally, so the ordering is stable
		$qb->addOrderBy('b.id', 'ASC');
		$qb->addGroupBy('b.id');

		if ($params->getLimit() !== -1) {
			$qb->setMaxResults($params->getLimit());
		}
		if ($params->getOffset() !== 0) {
			$qb->setFirstResult($params->getOffset());
		}
	}

	/**
	 * @throws UrlParseError
	 */
	private function _filterUrl(IQueryBuilder $qb, QueryParameters $params): void {
		if (($url = $params->getUrl()) !== null) {
			$normalized = $this->urlNormalizer->normalize($url);
			$qb->andWhere($qb->expr()->eq('b.url_hash', $qb->createPositionalParameter(hash('xxh128', $normalized))));
			$qb->andWhere($qb->expr()->eq('b.url', $qb->createPositionalParameter($normalized)));
		}
	}

	/**
	 * @param IQueryBuilder $qb
	 * @param QueryParameters $params
	 */
	private function _filterSearch(IQueryBuilder $qb, QueryParameters $params): void {
		$connectWord = 'AND';
		if ($params->getConjunction() === 'or') {
			$connectWord = 'OR';
		}

		$filters = $params->getSearch();

		if (count($filters) === 0) {
			return;
		}

		$filterExpressions = [];
		$otherColumns = ['b.url', 'b.title', 'b.description', 'b.text_content'];
		foreach ($filters as $filter) {
			$expr = [];
			foreach ($otherColumns as $col) {
				$expr[] = $qb->expr()->iLike(
					$qb->createFunction($qb->getColumnName($col)),
					$qb->createPositionalParameter('%' . $this->db->escapeLikeParameter(strtolower($filter)) . '%')
				);
			}
			// The tags are looked up in a subquery, so that this can be a WHERE condition. As a HAVING condition on the
			// aggregated tags it would only apply after all of the user's bookmarks have been sorted and grouped.
			// They come last, because the database doesn't need to look them up if one of the columns above matches.
			$tagQuery = $this->db->getQueryBuilder();
			$tagQuery->automaticTablePrefix(false);
			$tagQuery->select('ts.bookmark_id')
				->from('*PREFIX*bookmarks_tags', 'ts')
				->where($tagQuery->expr()->eq('ts.bookmark_id', 'b.id'))
				->andWhere($tagQuery->expr()->iLike('ts.tag', $qb->createPositionalParameter('%' . $this->db->escapeLikeParameter($filter) . '%')));
			$expr[] = $qb->createFunction('EXISTS(' . $tagQuery->getSQL() . ')');
			$filterExpressions[] = call_user_func_array([$qb->expr(), 'orX'], $expr);
		}
		if ($connectWord === 'AND') {
			$filterExpression = call_user_func_array([$qb->expr(), 'andX'], $filterExpressions);
		} else {
			$filterExpression = call_user_func_array([$qb->expr(), 'orX'], $filterExpressions);
		}
		if ($params->getDuplicated() || $params->getUntagged() || count($params->getTags()) > 0) {
			// If one of these filters leaves few bookmarks, it is much faster to search only those, after the grouping. As a
			// WHERE condition the search would come first and check all bookmarks. PostgreSQL could even go through the whole
			// folder tree again for each match, to see if it is a duplicate.
			$qb->andHaving($filterExpression);
		} else {
			$qb->andWhere($filterExpression);
		}
	}

	/**
	 * @param IQueryBuilder $qb
	 * @param QueryParameters $params
	 */
	private function _filterArchived(IQueryBuilder $qb, QueryParameters $params): void {
		if ($params->getArchived()) {
			$qb->andWhere($qb->expr()->isNotNull('b.archived_file'));
		}
	}

	/**
	 * @param IQueryBuilder $qb
	 * @param QueryParameters $params
	 */
	private function _filterUnavailable(IQueryBuilder $qb, QueryParameters $params): void {
		if ($params->getUnavailable()) {
			$qb->andWhere($qb->expr()->eq('b.available', $qb->createPositionalParameter(false, IQueryBuilder::PARAM_BOOL)));
		}
	}

	/**
	 * @param IQueryBuilder $qb
	 * @param QueryParameters $params
	 * @return void
	 */
	private function _filterDuplicated(IQueryBuilder $qb, QueryParameters $params) {
		if ($params->getDuplicated()) {
			$subQuery = $this->db->getQueryBuilder();
			$subQuery->automaticTablePrefix(false);
			$subQuery->select('trdup.parent_folder')
				->from('folder_tree', 'trdup')
				->where($subQuery->expr()->eq('b.id', 'trdup.item_id'))
				->andWhere($subQuery->expr()->neq('trdup.parent_folder', 'tree.parent_folder'))
				->andWhere($subQuery->expr()->eq('trdup.type', $qb->createPositionalParameter(TreeMapper::TYPE_BOOKMARK)))
				// Only live copies make a bookmark a duplicate; a trashed copy in another folder doesn't count.
				->andWhere($subQuery->expr()->isNull('trdup.soft_deleted_at'));
			$qb->andWhere($qb->createFunction('EXISTS(' . $subQuery->getSQL() . ')'));
		}
	}

	/**
	 * @param IQueryBuilder $qb
	 * @param QueryParameters $params
	 */
	private function _filterFolder(IQueryBuilder $qb, QueryParameters $params): void {
		if ($params->getFolder() !== null) {
			if ($params->getRecursive()) {
				$childFolders = \OCP\Server::get(TreeMapper::class)->findByAncestorFolder(TreeMapper::TYPE_FOLDER, $params->getFolder());
				$ids = [...array_map(fn (Folder $folder) => $folder->getId(), $childFolders), $params->getFolder()];
				$qb->andWhere($qb->expr()->in('tree.parent_folder', $qb->createPositionalParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
			} else {
				$qb->andWhere($qb->expr()->eq('tree.parent_folder', $qb->createPositionalParameter($params->getFolder(), IQueryBuilder::PARAM_INT)));
			}
		}
	}

	/**
	 * @param IQueryBuilder $qb
	 */
	private function _selectTags(IQueryBuilder $qb): void {
		$qb->leftJoin('b', '*PREFIX*bookmarks_tags', 't', $qb->expr()->eq('t.bookmark_id', 'b.id'));
		$qb->selectAlias($this->_getTagsColumn($qb), 'tags');
	}

	/**
	 * @param IQueryBuilder $qb
	 * @param QueryParameters $params
	 */
	private function _filterUntagged(IQueryBuilder $qb, QueryParameters $params): void {
		if ($params->getUntagged()) {
			$qb->andWhere($qb->expr()->isNull('t.bookmark_id'));
		}
	}

	/**
	 * @param IQueryBuilder $qb
	 * @param QueryParameters $params
	 */
	private function _filterTags(IQueryBuilder $qb, QueryParameters $params): void {
		if (count($params->getTags())) {
			foreach ($params->getTags() as $i => $tag) {
				$qb->leftJoin('b', '*PREFIX*bookmarks_tags', 'tg' . $i, $qb->expr()->eq('tg' . $i . '.bookmark_id', 'b.id'));
				$qb->andWhere($qb->expr()->eq('tg' . $i . '.tag', $qb->createPositionalParameter($tag)));
			}
		}
	}

	/**
	 * @param string $userId
	 * @return int
	 * @throws Exception
	 */
	public function countDeleted(string $userId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->count('b.id'), 'count');
		$qb
			->from('bookmarks', 'b')
			->innerJoin('b', 'bookmarks_tree', 'tr', 'b.id = tr.id AND tr.type = ' . $qb->createPositionalParameter(TreeMapper::TYPE_BOOKMARK))
			->where($qb->expr()->eq('b.user_id', $qb->createPositionalParameter($userId)))
			->andWhere($qb->expr()->isNotNull('tr.soft_deleted_at'));
		$result = $qb->executeQuery();
		$userOwnerDeletedCount = $result->fetch(PDO::FETCH_COLUMN);
		$result->closeCursor();

		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->count('b.id'), 'count');
		$qb
			->from('bookmarks', 'b')
			->innerJoin('b', 'bookmarks_tree', 'tr', 'b.id = tr.id AND tr.type = ' . $qb->createPositionalParameter(TreeMapper::TYPE_BOOKMARK))
			->innerJoin('tr', 'bookmarks_shared_folders', 'sf', $qb->expr()->eq('tr.parent_folder', 'sf.folder_id'))
			->where($qb->expr()->eq('sf.user_id', $qb->createPositionalParameter($userId)))
			->andWhere($qb->expr()->isNotNull('tr.soft_deleted_at'));
		$result = $qb->executeQuery();
		$foreignDeletedCount = $result->fetch(PDO::FETCH_COLUMN);
		$result->closeCursor();

		return $userOwnerDeletedCount + $foreignDeletedCount;
	}

	/**
	 * @param string $userId
	 * @return int
	 */
	public function countArchived(string $userId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->count('b.id'), 'count');
		$qb
			->from('bookmarks', 'b')
			->innerJoin('b', 'bookmarks_tree', 'tr', 'b.id = tr.id AND tr.type = ' . $qb->createPositionalParameter(TreeMapper::TYPE_BOOKMARK) . ' AND tr.soft_deleted_at is NULL')
			->where($qb->expr()->eq('b.user_id', $qb->createPositionalParameter($userId)))
			->andWhere($qb->expr()->isNotNull('b.archived_file'));
		$result = $qb->executeQuery();
		$userOwnerArchivedCount = $result->fetch(PDO::FETCH_COLUMN);
		$result->closeCursor();

		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->count('b.id'), 'count');
		$qb
			->from('bookmarks', 'b')
			->innerJoin('b', 'bookmarks_tree', 'tr', 'b.id = tr.id AND tr.type = ' . $qb->createPositionalParameter(TreeMapper::TYPE_BOOKMARK) . ' AND tr.soft_deleted_at is NULL')
			->innerJoin('tr', 'bookmarks_shared_folders', 'sf', $qb->expr()->eq('tr.parent_folder', 'sf.folder_id'))
			->where($qb->expr()->eq('sf.user_id', $qb->createPositionalParameter($userId)))
			->andWhere($qb->expr()->isNotNull('b.archived_file'));
		$result = $qb->executeQuery();
		$foreignArchivedCount = $result->fetch(PDO::FETCH_COLUMN);
		$result->closeCursor();

		return $userOwnerArchivedCount + $foreignArchivedCount;
	}

	/**
	 * @param string $userId
	 * @return int
	 * @throws Exception
	 */
	public function countAllClicks(string $userId): int {
		// Sum clicks across the recursive folder_tree CTE so that bookmarks nested in subfolders of
		// shared folders are included. Because the CTE yields one row per (bookmark, reachable
		// parent_folder), we first deduplicate to one row per bookmark and then sum, so a bookmark
		// reachable through several folders doesn't have its clicks counted more than once.
		// Hand-rolled queries against the raw bookmarks_tree table missed the nested case entirely.
		$rootFolder = $this->folderMapper->findRootFolder($userId);
		[$cte, $params, $paramTypes] = $this->generateCTE($rootFolder->getId(), false);

		$qb = $this->db->getQueryBuilder();
		$qb->automaticTablePrefix(false);
		$qb->selectDistinct(['b.id', 'b.clickcount'])
			->from('*PREFIX*bookmarks', 'b')
			->innerJoin('b', 'folder_tree', 'tree', 'tree.item_id = b.id AND tree.type = ' . $qb->createPositionalParameter(TreeMapper::TYPE_BOOKMARK) . ' AND tree.soft_deleted_at is NULL')
			->where($qb->expr()->neq('b.clickcount', $qb->createPositionalParameter(0, IQueryBuilder::PARAM_INT)));

		$finalQuery = $cte . ' SELECT COALESCE(SUM(sub.clickcount), 0) FROM (' . $qb->getSQL() . ') sub';
		$params = array_merge($params, $qb->getParameters());
		$paramTypes = array_merge($paramTypes, $qb->getParameterTypes());

		$result = $this->db->executeQuery($finalQuery, $params, $paramTypes);
		$count = (int)$result->fetchOne();
		$result->closeCursor();

		return $count;
	}

	/**
	 * @param string $userId
	 * @return int
	 * @throws Exception
	 */
	public function countWithClicks(string $userId): int {
		// Count clicked bookmarks against the recursive folder_tree CTE so that bookmarks nested in
		// subfolders of shared folders are included, and count each bookmark once (COUNT DISTINCT).
		// Hand-rolled queries against the raw bookmarks_tree table miss everything that only becomes
		// visible through the recursive expansion, which made this method under-count.
		$rootFolder = $this->folderMapper->findRootFolder($userId);
		[$cte, $params, $paramTypes] = $this->generateCTE($rootFolder->getId(), false);

		$qb = $this->db->getQueryBuilder();
		$qb->automaticTablePrefix(false);
		$qb->select($qb->createFunction('COUNT(DISTINCT b.id)'))
			->from('*PREFIX*bookmarks', 'b')
			->innerJoin('b', 'folder_tree', 'tree', 'tree.item_id = b.id AND tree.type = ' . $qb->createPositionalParameter(TreeMapper::TYPE_BOOKMARK) . ' AND tree.soft_deleted_at is NULL')
			->where($qb->expr()->neq('b.clickcount', $qb->createPositionalParameter(0, IQueryBuilder::PARAM_INT)));

		$finalQuery = $cte . ' ' . $qb->getSQL();
		$params = array_merge($params, $qb->getParameters());
		$paramTypes = array_merge($paramTypes, $qb->getParameterTypes());

		$result = $this->db->executeQuery($finalQuery, $params, $paramTypes);
		$count = (int)$result->fetchOne();
		$result->closeCursor();

		return $count;
	}

	/**
	 * @param string $userId
	 * @return int
	 * @throws Exception
	 */
	public function countUnavailable(string $userId): int {
		// Count unavailable bookmarks the exact same way the "Unavailable" list is computed in
		// findAll(): against the recursive folder_tree CTE (which covers nested folders and
		// bookmarks inside shared folders/subfolders) and using the same _filterUnavailable()
		// predicate. Hand-rolled queries against the raw bookmarks_tree table miss everything that
		// only becomes visible through the recursive expansion, which made this method under-count.
		$rootFolder = $this->folderMapper->findRootFolder($userId);
		[$cte, $params, $paramTypes] = $this->generateCTE($rootFolder->getId(), false);

		$qb = $this->db->getQueryBuilder();
		$qb->automaticTablePrefix(false);
		$qb->select($qb->createFunction('COUNT(DISTINCT b.id)'))
			->from('*PREFIX*bookmarks', 'b')
			->innerJoin('b', 'folder_tree', 'tree', 'tree.item_id = b.id AND tree.type = ' . $qb->createPositionalParameter(TreeMapper::TYPE_BOOKMARK) . ' AND tree.soft_deleted_at is NULL');

		$queryParams = new QueryParameters();
		$queryParams->setUnavailable(true);
		$this->_filterUnavailable($qb, $queryParams);

		$finalQuery = $cte . ' ' . $qb->getSQL();
		$params = array_merge($params, $qb->getParameters());
		$paramTypes = array_merge($paramTypes, $qb->getParameterTypes());

		$result = $this->db->executeQuery($finalQuery, $params, $paramTypes);
		$count = (int)$result->fetchOne();
		$result->closeCursor();

		return $count;
	}

	/**
	 * @param string $userId
	 * @return int
	 * @throws Exception
	 */
	public function countDuplicated(string $userId): int {
		$rootFolder = $this->folderMapper->findRootFolder($userId);
		[$cte, $params, $paramTypes] = $this->generateCTE($rootFolder->getId(), false);

		$qb = $this->db->getQueryBuilder();
		$qb->automaticTablePrefix(false);
		$qb->select('tree.item_id')
			->from('folder_tree', 'tree')
			->where($qb->expr()->eq('tree.type', $qb->createPositionalParameter(TreeMapper::TYPE_BOOKMARK)))
			->andWhere($qb->expr()->isNull('tree.soft_deleted_at'))
			->groupBy('tree.item_id')
			->having('COUNT(DISTINCT tree.parent_folder) > 1');

		$finalQuery = $cte . ' SELECT COUNT(*) FROM (' . $qb->getSQL() . ') dup';
		$params = array_merge($params, $qb->getParameters());
		$paramTypes = array_merge($paramTypes, $qb->getParameterTypes());

		$result = $this->db->executeQuery($finalQuery, $params, $paramTypes);
		$count = (int)$result->fetchOne();
		$result->closeCursor();

		return $count;
	}

	/**
	 * The four tree-based counts of the app page, from a single pass over the folder_tree CTE.
	 * countDuplicated(), countUnavailable(), countAllClicks() and countWithClicks() each expand the
	 * whole tree on their own, which takes about half a second each for a user with 100k bookmarks.
	 * Returns the same numbers as those four methods (tests/BookmarkMapperTest.php checks that).
	 *
	 * @param string $userId
	 * @return array{duplicated: int, unavailable: int, allClicks: int, withClicks: int}
	 * @throws Exception
	 */
	public function countPageStats(string $userId): array {
		$rootFolder = $this->folderMapper->findRootFolder($userId);
		[$cte, $params, $paramTypes] = $this->generateCTE($rootFolder->getId(), false);

		// One row per live bookmark: the number of distinct folders it is in, plus its own columns.
		// LEFT JOIN because countDuplicated() counts tree entries without the bookmarks table; the
		// other three need a bookmark row, which they get: NULL never matches the CASEs or adds to SUM.
		$qb = $this->db->getQueryBuilder();
		$qb->automaticTablePrefix(false);
		$qb->select('tree.item_id', 'b.available', 'b.clickcount')
			->selectAlias($qb->createFunction('COUNT(DISTINCT tree.parent_folder)'), 'folders')
			->from('folder_tree', 'tree')
			->leftJoin('tree', '*PREFIX*bookmarks', 'b', 'b.id = tree.item_id')
			->where($qb->expr()->eq('tree.type', $qb->createPositionalParameter(TreeMapper::TYPE_BOOKMARK)))
			->andWhere($qb->expr()->isNull('tree.soft_deleted_at'))
			->groupBy('tree.item_id', 'b.available', 'b.clickcount');

		$outer = $this->db->getQueryBuilder();
		$notAvailable = $outer->createPositionalParameter(false, IQueryBuilder::PARAM_BOOL);
		$noClicks = $outer->createPositionalParameter(0, IQueryBuilder::PARAM_INT);
		$finalQuery = $cte . ' SELECT'
			. ' SUM(CASE WHEN x.folders > 1 THEN 1 ELSE 0 END) AS duplicated,'
			. ' SUM(CASE WHEN x.available = ' . $notAvailable . ' THEN 1 ELSE 0 END) AS unavailable,'
			. ' SUM(x.clickcount) AS all_clicks,'
			. ' SUM(CASE WHEN x.clickcount <> ' . $noClicks . ' THEN 1 ELSE 0 END) AS with_clicks'
			. ' FROM (' . $qb->getSQL() . ') x';
		// placeholders in SQL order: the CTE's, then the outer SELECT's, then the subquery's
		$params = array_merge($params, $outer->getParameters(), $qb->getParameters());
		$paramTypes = array_merge($paramTypes, $outer->getParameterTypes(), $qb->getParameterTypes());

		$result = $this->db->executeQuery($finalQuery, $params, $paramTypes);
		$row = $result->fetch(PDO::FETCH_ASSOC);
		$result->closeCursor();

		return [
			'duplicated' => (int)($row['duplicated'] ?? 0),
			'unavailable' => (int)($row['unavailable'] ?? 0),
			'allClicks' => (int)($row['all_clicks'] ?? 0),
			'withClicks' => (int)($row['with_clicks'] ?? 0),
		];
	}

	/**
	 * @param string $token
	 * @param QueryParameters $queryParams
	 *
	 *
	 * @return Bookmark[]
	 *
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 *
	 * @psalm-return array<array-key, Bookmark>
	 */
	public function findAllInPublicFolder(string $token, QueryParameters $queryParams, $withGroupBy = true): array {
		/** @var PublicFolder $publicFolder */
		$publicFolder = $this->publicMapper->find($token);
		/** @var Folder $folder */
		$folder = $this->folderMapper->find($publicFolder->getFolderId());

		// gives us all bookmarks in this folder, recursively
		[$cte, $params, $paramTypes] = $this->generateCTE($folder->getId(), false);

		$qb = $this->db->getQueryBuilder();
		$qb->automaticTablePrefix(false);
		$bookmark_cols = array_map(static function ($c) {
			return 'b.' . $c;
		}, Bookmark::$columns);

		$qb->select($bookmark_cols);
		$qb->groupBy($bookmark_cols);

		if ($withGroupBy) {
			$this->_selectFolders($qb, false);
			$this->_selectTags($qb);
		}

		$qb
			->from('*PREFIX*bookmarks', 'b')
			->innerJoin('b', 'folder_tree', 'tree', 'tree.item_id = b.id AND tree.type = ' . $qb->createPositionalParameter(TreeMapper::TYPE_BOOKMARK) . ' AND tree.soft_deleted_at is NULL');

		$this->_filterUrl($qb, $queryParams);
		$this->_filterArchived($qb, $queryParams);
		$this->_filterUnavailable($qb, $queryParams);
		$this->_filterDuplicated($qb, $queryParams);
		$this->_filterFolder($qb, $queryParams);
		$this->_filterTags($qb, $queryParams);
		$this->_filterUntagged($qb, $queryParams);
		$this->_filterSearch($qb, $queryParams);
		$this->_sortAndPaginate($qb, $queryParams);

		$finalQuery = $cte . ' ' . $qb->getSQL();
		$params = array_merge($params, $qb->getParameters());
		$paramTypes = array_merge($paramTypes, $qb->getParameterTypes());

		return $this->findEntitiesWithRawQuery($finalQuery, $params, $paramTypes);
	}

	/**
	 * @param int $limit
	 * @param int $stalePeriod
	 *
	 * @return Bookmark[]
	 *
	 * @psalm-return array<array-key, Bookmark>
	 */
	public function findPendingPreviews(int $limit, int $stalePeriod): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select(Bookmark::$columns);
		$qb->from('bookmarks', 'b');
		$qb->where($qb->expr()->lt('last_preview', $qb->createPositionalParameter($this->time->getTime() - $stalePeriod, IQueryBuilder::PARAM_INT)));
		$qb->orWhere($qb->expr()->isNull('last_preview'));
		$qb->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/**
	 * @return void
	 * @throws Exception
	 */
	public function clearLastPreviews(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('bookmarks');
		$qb->set('last_preview', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT));
		$qb->executeStatement();
	}

	/**
	 * @psalm-param Bookmark $entity
	 * @param Entity $entity
	 *
	 * @return Bookmark
	 * @psalm-return Bookmark
	 * @throws Exception
	 */
	public function delete(Entity $entity): Bookmark {
		$this->eventDispatcher->dispatch(
			BeforeDeleteEvent::class,
			new BeforeDeleteEvent(TreeMapper::TYPE_BOOKMARK, $entity->getId())
		);

		$returnedEntity = parent::delete($entity);
		if (isset($this->userBookmarkCount[$entity->getUserId()])) {
			$this->userBookmarkCount[$entity->getUserId()] -= 1;
		}

		$id = $entity->getId();

		$qb = $this->deleteTagsQuery;
		$qb->setParameter('id', $id);
		$qb->executeStatement();

		return $returnedEntity;
	}

	/**
	 * @psalm-param Bookmark $entity
	 * @param Entity $entity
	 * @return Bookmark
	 * @throws UrlParseError
	 */
	public function update(Entity $entity): Bookmark {
		// normalize url
		if ($entity->isWebLink()) {
			$entity->setUrl($this->urlNormalizer->normalize($entity->getUrl()));
		}
		$entity->setUrlHash(hash('xxh128', $entity->getUrl()));
		$entity->setLastmodified(time());
		$updatedFields = array_keys($entity->getUpdatedFields());
		parent::update($entity);
		$this->eventDispatcher->dispatchTyped(new ManipulateEvent('bookmark', $entity->getId(), $updatedFields));
		return $entity;
	}

	/**
	 * @psalm-param Bookmark $entity
	 * @param Entity $entity
	 * @return Bookmark
	 * @throws AlreadyExistsError
	 * @throws UrlParseError
	 * @throws UserLimitExceededError
	 */
	public function insert(Entity $entity): Bookmark {
		// Enforce user limit
		if ($this->limit > 0 && $this->limit <= $this->countBookmarksOfUser($entity->getUserId())) {
			throw new UserLimitExceededError('Exceeded user limit of ' . $this->limit . ' bookmarks');
		}

		// normalize url
		if ($entity->isWebLink()) {
			$entity->setUrl($this->urlNormalizer->normalize($entity->getUrl()));
		}
		$entityToInsert = new Bookmark();
		foreach ($entity->getUpdatedFields() as $field => $_value) {
			$value = $entity->{'get' . ucfirst($field)}();
			$entityToInsert->{'set' . ucfirst($field)}($value);
		}

		$entityToInsert->setUrlHash(hash('xxh128', $entity->getUrl()));

		if ($entityToInsert->getAdded() === null) {
			$entityToInsert->setAdded(time());
		}
		$entityToInsert->setLastmodified(time());
		$entityToInsert->setLastPreview(0);
		$entityToInsert->setClickcount(0);

		// Wrap the insert in a (possibly nested) transaction so that a failed
		// statement – e.g. a unique constraint violation when the URL already
		// exists – can be rolled back cleanly. When this runs inside a larger
		// transaction (e.g. the HTML importer) Nextcloud uses a SAVEPOINT, so
		// rolling back discards only the failed INSERT instead of poisoning or
		// committing the outer transaction. This keeps the connection usable for
		// the insertOrUpdate() fallback below on SQLite, MySQL and Postgres alike.
		$this->db->beginTransaction();
		try {
			parent::insert($entityToInsert);
			$this->db->commit();
		} catch (Exception $e) {
			$this->db->rollBack();
			if ($e->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new AlreadyExistsError('A bookmark with this URL already exists');
			}
			throw $e;
		}
		if (isset($this->userBookmarkCount[$entityToInsert->getUserId()])) {
			$this->userBookmarkCount[$entityToInsert->getUserId()] += 1;
		}
		$this->eventDispatcher->dispatchTyped(new InsertEvent('bookmark', $entityToInsert->getId()));
		return $entityToInsert;
	}

	/**
	 * @psalm-param Bookmark $entity
	 * @param Entity $entity
	 * @param string[] $preserveFields Fields of an already existing bookmark that
	 *                                 must not be overwritten with the values of
	 *                                 $entity, e.g. because the caller derived
	 *                                 those from scraping rather than from user
	 *                                 input. Only takes effect when the insert
	 *                                 turns out to be an update.
	 * @return Bookmark
	 * @throws AlreadyExistsError
	 * @throws UrlParseError
	 * @throws UserLimitExceededError|MultipleObjectsReturnedException
	 */
	public function insertOrUpdate(Entity $entity, array $preserveFields = []): Bookmark {
		try {
			$newEntity = $this->insert($entity);
		} catch (AlreadyExistsError) {
			try {
				$bookmark = $this->findByUrl($entity->getUserId(), $entity->getUrl());
				foreach ($entity->getUpdatedFields() as $field => $_value) {
					if (in_array($field, $preserveFields, true)) {
						continue;
					}
					$value = $entity->{'get' . ucfirst($field)}();
					$bookmark->{'set' . ucfirst($field)}($value);
				}
				$newEntity = $this->update($bookmark);
			} catch (DoesNotExistException) {
				$newEntity = $this->insert($entity);
			}
		}

		return $newEntity;
	}

	/**
	 * @throws Exception
	 */
	public function countBookmarksOfUser(string $userId) : int {
		if (isset($this->userBookmarkCount[$userId])) {
			return $this->userBookmarkCount[$userId];
		}
		$qb = $this->db->getQueryBuilder();
		$qb
			->select($qb->func()->count('id'))
			->from('bookmarks')
			->where($qb->expr()->eq('user_id', $qb->createPositionalParameter($userId)));
		$result = $qb->executeQuery();
		$count = $result->fetchOne();
		if ($count === false) {
			$count = 0;
		}
		$result->closeCursor();
		$this->userBookmarkCount[$userId] = (int)$count;
		return (int)$count;
	}

	/**
	 * Returns the list of possible sort by columns.
	 *
	 * @return string[]
	 */
	private function getSortByColumns(): array {
		$treeFields = [
			'index',
		];
		return array_merge(Bookmark::$columns, $treeFields);
	}

	/**
	 * @return string
	 */
	private function getDbType(): string {
		return $this->config->getSystemValue('dbtype', 'sqlite');
	}

	/**
	 * @param IQueryBuilder $qb
	 */
	private function _selectFolders(IQueryBuilder $qb, bool $isSoftDeleted): void {
		$qb->leftJoin('b', '*PREFIX*bookmarks_tree', 'tr2', 'b.id = tr2.id AND tr2.type = ' . $qb->createPositionalParameter(TreeMapper::TYPE_BOOKMARK) . ($isSoftDeleted ? ' AND tr2.soft_deleted_at is NOT NULL' : ' AND tr2.soft_deleted_at is NULL'));
		if ($this->getDbType() === 'pgsql') {
			$folders = $qb->createFunction('array_to_string(array_agg(' . $qb->getColumnName('tr2.parent_folder') . "), ',')");
		} else {
			$folders = $qb->createFunction('GROUP_CONCAT(' . $qb->getColumnName('tr2.parent_folder') . ')');
		}
		$qb->selectAlias($folders, 'folders');
	}

	/**
	 * @param IQueryBuilder $qb
	 * @return IQueryFunction
	 */
	private function _getTagsColumn(IQueryBuilder $qb) : IQueryFunction {
		$dbType = $this->getDbType();
		if ($dbType === 'pgsql') {
			$tagsCol = $qb->createFunction('array_to_string(array_agg(' . $qb->getColumnName('t.tag') . "), ',')");
		} else {
			$tagsCol = $qb->createFunction('IFNULL(GROUP_CONCAT(' . $qb->getColumnName('t.tag') . "), '')");
		}
		return $tagsCol;
	}

	/**
	 * @param string $userId
	 * @return string[]
	 */
	private function _findSharersFor(string $userId) :array {
		return array_map(static function (Share $share) {
			return  $share->getOwner();
		}, $this->shareMapper->findByUser($userId));
	}

	public function getIterator(string $userId, QueryParameters $queryParams): \Generator {
		$rootFolder = $this->folderMapper->findRootFolder($userId);
		// gives us all bookmarks in this folder, recursively
		[$cte, $params, $paramTypes] = $this->generateCTE($rootFolder->getId(), $queryParams->getSoftDeletedFolders());

		$qb = $this->db->getQueryBuilder();
		$bookmark_cols = array_map(static function ($c) {
			return 'b.' . $c;
		}, Bookmark::$columns);

		$qb->select($bookmark_cols);
		$qb->groupBy($bookmark_cols);

		$qb->automaticTablePrefix(false);

		$qb
			->from('*PREFIX*bookmarks', 'b')
			->innerJoin('b', 'folder_tree', 'tree', 'tree.item_id = b.id AND tree.type = ' . $qb->createPositionalParameter(TreeMapper::TYPE_BOOKMARK)
				. ($queryParams->getSoftDeleted() ? ' AND tree.soft_deleted_at is NOT NULL' : ' AND tree.soft_deleted_at is NULL'));

		$this->_filterUrl($qb, $queryParams);
		$this->_filterArchived($qb, $queryParams);
		$this->_filterUnavailable($qb, $queryParams);
		$this->_filterDuplicated($qb, $queryParams);
		$this->_filterFolder($qb, $queryParams);
		$this->_filterTags($qb, $queryParams);
		$this->_filterUntagged($qb, $queryParams);
		$this->_filterSearch($qb, $queryParams);
		$this->_sortAndPaginate($qb, $queryParams);

		$finalQuery = $cte . ' ' . $qb->getSQL();

		$params = array_merge($params, $qb->getParameters());
		$paramTypes = array_merge($paramTypes, $qb->getParameterTypes());
		return $this->getIteratorWithRawQuery($finalQuery, $params, $paramTypes);
	}
}
