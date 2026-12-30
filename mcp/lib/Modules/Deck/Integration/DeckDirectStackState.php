<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\{Acl, StackMapper};
use OCA\Deck\Service\PermissionService;

/** Native active-list facts for simple direct operations; never grants access or exposes list contents. */
final class DeckDirectStackState {
	/** @param DeckServiceContext $services Request-local native services bound to the actor. */
	public function __construct(private DeckServiceContext $services) {}

	/**
	 * Check active parents and reject moves that would implicitly complete/reopen a card.
	 * StackMapper::findAll reads active lists afresh; find(id) may return an earlier cached entity.
	 * Deck versions without the done-column API have no such side effect.
	 *
	 * @param string $uid Authenticated actor, already admitted by the scoped gateway.
	 * @param int $board Board checked by the scoped gateway.
	 * @param int $source The affected list.
	 * @param int|null $destination Move target, otherwise null.
	 * @return bool Whether these list facts are eligible for a direct effect.
	 * @throws \Throwable Unknown native state never authorizes.
	 */
	public function admits(string $uid, int $board, int $source, ?int $destination = null): bool {
		$this->services->bindUser($uid);
		/** @var PermissionService $permissions */
		$permissions = $this->services->get(PermissionService::class);
		$permissions->checkPermission(null, $board, Acl::PERMISSION_EDIT);
		/** @var StackMapper $stacks */
		$stacks = $this->services->get(StackMapper::class);
		$from = $to = null;
		foreach ($stacks->findAll($board) as $list) {
			if ((int)$list->getId() === $source) { $from = $list; }
			if ($destination !== null && (int)$list->getId() === $destination) { $to = $list; }
		}
		if ($from === null || ($destination !== null && $to === null)) {
			return false;
		}
		if ($destination === null || $destination === $source) {
			return true;
		}
		$fromHasDone = property_exists($from, 'isDoneColumn');
		$toHasDone = property_exists($to, 'isDoneColumn');
		if (!$fromHasDone && !$toHasDone) {
			return !method_exists($stacks, 'findDoneColumnForBoard');
		}
		return $fromHasDone && $toHasDone && !$from->getIsDoneColumn() && !$to->getIsDoneColumn();
	}
}
