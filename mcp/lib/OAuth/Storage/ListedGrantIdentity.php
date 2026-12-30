<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\OAuth\Storage;

use OCA\Mcp\Platform\Auth\ConnectionIdentity;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Read-only grant identity lookup for administration; token hashes never enter this read model. */
class ListedGrantIdentity {
	private const TOKENS = 'mcp_oauth_tokens';

	public function __construct(private IDBConnection $db) {}

	/** Non-secret identity of an unexpired listed grant. Does not authenticate a client or authorize its actions. */
	public function find(int $id, int $now): ?ConnectionIdentity {
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('id', 'user_id', 'client_id', 'created_at', 'scope')->from(self::TOKENS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gte('refresh_expires', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1)->executeQuery();
		try {
			$row = $result->fetch();
			return $row === false || !in_array('mcp', explode(' ', (string)$row['scope']), true) ? null
				: new ConnectionIdentity((string)$row['user_id'], (string)$row['client_id'], (int)$row['id'], (int)$row['created_at']);
		} finally {
			$result->closeCursor();
		}
	}

}
