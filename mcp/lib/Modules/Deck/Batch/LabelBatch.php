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

/** A bounded, sequential batch of existing single-item operations, with fresh admission and observed receipts. */
final class LabelBatch {
	public const CREATE = 'deck_create_labels';
	public const CLASSIFY = 'deck_classify_cards';
	public const MAX_ITEMS = 60;
	public const MAX_CHANGES = 300;

	public function __construct(private DeckExecutionContext $context, private LabelBatchPreview $planner) {}


	public function execute(string $tool, array $arguments, string $uid): array {
		$plan = $this->planner->preview($tool, $arguments, $uid);
		PlanState::require($arguments);
		if (!PlanState::matches($plan[PlanState::ARGUMENT], $arguments)
			|| ($plan['shared'] !== [] && ($arguments['confirm_shared'] ?? false) !== true)) {
			throw new PlanChanged($plan);
		}
		$results = [];
		$stopped = false;
		$verified = 0;
		foreach ($plan['items'] as $index => $item) {
			$input = $item['input'];
			$identity = $tool === self::CREATE ? ['title' => $input['title']] : ['cardId' => $input['cardId']];
			if ($stopped) {
				$results[] = ['index' => $index, 'status' => 'not_attempted'] + $identity;
				continue;
			}
			try {
				// Single handlers recompute their own plan and check their native permissions. Never change
				// the approved per-item fingerprint, even when earlier items have already succeeded.
				$single = $this->context->execute($tool === self::CREATE ? CreateLabelHandler::TOOL : EditCardLabelsHandler::TOOL,
					$input + ['confirm' => true, 'confirm_shared' => ($arguments['confirm_shared'] ?? false) === true,
						PlanState::ARGUMENT => $item['plan'][PlanState::ARGUMENT]], $uid);
				$payload = json_decode($single['content'][0]['text'] ?? '', true);
				if (($single['isError'] ?? false) === true) {
					$results[] = ['index' => $index, 'status' => 'failed', 'message' => $single['content'][0]['text'] ?? 'Write refused.'] + $identity;
					$stopped = true;
					continue;
				}
				$observed = is_array($payload) && ($payload['confirmed'] ?? null) === true
					&& $this->verify($tool, $uid, $item, $payload);
				$status = $observed ? 'verified' : 'uncertain';
				$results[] = ['index' => $index, 'status' => $status, 'receipt' => is_array($payload) ? array_intersect_key($payload, array_flip(['confirmed', 'partial', 'label', 'board', 'changed', 'labels', 'labelsCurrent', 'lastObservedLabels', 'added', 'removed', 'applied', 'pending', 'warnings', 'message'])) : null] + $identity;
				if ($observed) { $verified++; } else { $stopped = true; }
			} catch (PlanChanged $error) {
				$results[] = ['index' => $index, 'status' => 'failed', 'message' => 'The item changed before the write.'] + $identity;
				$stopped = true;
			} catch (\Throwable $error) {
				// A failure after a possible effect cannot authorize a duplicate attempt.
				$results[] = ['index' => $index, 'status' => 'uncertain', 'message' => DeckErrors::messageFor($error)] + $identity;
				$stopped = true;
			}
		}
		return ToolResult::json(['confirmed' => $verified === count($results), 'partial' => $verified !== count($results),
			'count' => count($results), 'verifiedCount' => $verified, 'items' => $results,
			'message' => $stopped ? 'Batch stopped. Inspect uncertain and unattempted items before retrying.' : 'All requested items verified against Deck.']);
	}

	private function verify(string $tool, string $uid, array $item, array $payload): bool {
		$input = $item['input'];
		if ($tool === self::CREATE) {
			$id = $payload['label']['id'] ?? null;
			if (!is_int($id) || $id < 1) { return false; }
			$catalogState = $this->context->gateway()->boardLabels()->boardLabelState($uid, $input['boardId']);
			if ($catalogState['boardId'] !== $input['boardId']) { return false; }
			$catalog = $catalogState['labels'];
			foreach ($catalog as $label) {
				if ($label['id'] === $id && $label['title'] === $input['title']
					&& $label['color'] === $item['plan']['label']['color']) { return true; }
			}
			return false;
		}
		$state = $this->context->gateway()->cardLabelState($uid, $input['cardId'], CardLabelChanges::requested($input));
		$actual = array_column($state['labels'], 'id');
		$expected = array_column($item['plan']['after'], 'id');
		sort($actual);
		sort($expected);
		return $actual === $expected;
	}
}
