<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Batch;

use OCA\Mcp\Modules\Deck\DeckExecutionContext;
use OCA\Mcp\Modules\Deck\Labels\{CreateLabelHandler, CreateLabelPreview, LabelInput};
use OCA\Mcp\Modules\Deck\Editing\{CardLabelChanges, EditCardLabelsHandler, EditCardLabelsPreview};
use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState};
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Deck\Integration\DeckErrors;

/** Read-only batch planner. No native effects. */
final class LabelBatchPreview {
	public function __construct(private DeckExecutionContext $context) {}

	/** All items must be valid and readable/editable at preflight. There is no write in this method. */
	public function preview(string $tool, array $arguments, string $uid): array {
		$this->context->requireApp($uid);
		if (!in_array($tool, [LabelBatch::CREATE, LabelBatch::CLASSIFY], true) || !is_array($arguments['items'] ?? null)
			|| !array_is_list($arguments['items']) || count($arguments['items']) < 1 || count($arguments['items']) > LabelBatch::MAX_ITEMS) {
			throw new ArgumentValidationException('Invalid argument: items', 'items', 'One to 60 items are required.');
		}
		$items = [];
		$seen = [];
		$shared = [];
		$changes = 0;
		foreach ($arguments['items'] as $item) {
			if ($tool === LabelBatch::CREATE) {
				$input = ['boardId' => $arguments['boardId'], 'title' => LabelInput::title($item['title'])];
				if (isset($item['color'])) { $input['color'] = LabelInput::color($item['color']); }
				$key = mb_strtolower($input['title']);
				$plan = (new CreateLabelPreview($this->context))->plan($input, $uid);
			} else {
				$input = ['cardId' => $item['cardId']] + CardLabelChanges::parse($item);
				$key = $input['cardId'];
				$changes += count($input['add']) + count($input['remove']);
				$plan = (new EditCardLabelsPreview($this->context))->plan($input, $uid);
			}
			if (isset($seen[$key]) || $changes > LabelBatch::MAX_CHANGES) {
				throw new ArgumentValidationException('Invalid argument: items', 'items', 'Unique targets and at most 300 label changes per batch required.');
			}
			$seen[$key] = true;
			$items[] = ['input' => $input, 'plan' => $plan];
			foreach ($plan['shared'] ?? [] as $board) { $shared[] = $board; }
		}
		$plan = ['action' => $tool, 'count' => count($items), 'items' => $items, 'shared' => $shared,
			'message' => 'All targets are checked before writing. Writes are sequential, not atomic. A failed or uncertain item stops the batch; inspect its result and the unattempted items before retrying.'];
		// Sign the normalized effect arguments and each single-item HMAC.
		return $plan + [PlanState::ARGUMENT => $this->context->planState()->of($tool, $uid, $plan)];
	}

}
