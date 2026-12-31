<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Deck;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** Label catalog writes use deck.labels independently, preserving cards and their other assigned labels. */
#[Group('deck')]
final class BoardLabelsOAuthHttpTest extends OAuthDeckTestCase {
	/** @return void Create/update/delete are observed in raw native catalog and assignment rows, never in the receipt alone. */
	public function testOAuthBoardLabelLifecycleKeepsOtherLabelsAndCards(): void {
		$this->withDeck(function ($client, array $f, array $foreign, \Closure $native): void {
			$baseline = $native();
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$made = $flow->confirm('deck_create_label', ['boardId' => $f['boardId'], 'title' => 'Q3 new OAuth label', 'color' => 'abcdef'], 'deck', 'labels', $native);
			$id = (int)$made->json()['label']['id'];
			self::assertCount(count($baseline[0]['labels']) + 1, $native()[0]['labels']);
			self::assertArrayNotHasKey($id, $baseline[0]['labels']);
			self::assertSame('Q3 new OAuth label', $native()[0]['labels'][$id]['title']);
			Server::get(GrantPolicy::class)->setGrant($this->uid, 'deck', 'labels', true);
			$state = $native();
			OAuthRefusal::tool($client->tool('deck_create_label', ['boardId' => $f['boardId'], 'title' => 'Q3 new OAuth label']));
			self::assertSame($state, $native(), 'A duplicate title is not created again');
			OAuthRefusal::tool($client->tool('deck_update_label', ['labelId' => $foreign['keepLabelId'], 'title' => 'Refused']));
			self::assertSame($state, $native());
			$flow->confirm('deck_update_label', ['labelId' => $id, 'title' => 'Q3 renamed OAuth label', 'color' => 'fedcba'], 'deck', 'labels', $native);
			self::assertSame('Q3 renamed OAuth label', $native()[0]['labels'][$id]['title']);
			self::assertSame('fedcba', strtolower($native()[0]['labels'][$id]['color']));
			$flow->confirm('deck_edit_card_labels', ['cardId' => $f['cardId'], 'add' => [$id]], 'deck', 'edit', $native);
			$flow->confirm('deck_delete_label', ['labelId' => $id], 'deck', 'labels', $native);
			$after = $native();
			self::assertArrayNotHasKey($id, $after[0]['labels']);
			self::assertSame($baseline[0]['labelsAssigned'], $after[0]['labelsAssigned'], 'Only assignments of the deleted label are removed');
			foreach ($baseline[0]['cards'] as $cardId => $card) {
				foreach (['id', 'title', 'description', 'stack_id', 'deleted_at', 'done', 'archived'] as $field) {
					self::assertSame($card[$field], $after[0]['cards'][$cardId][$field]);
				}
			}
			self::assertSame($baseline[1], $after[1]);
		});
	}
	/** Execute real OAuth batches, verifying native catalog and assignments, with preflight refusals. */
	public function testTrustedBatchesPreserveExistingLabelsAndRefuseForeignTargets(): void {
		$this->withDeck(function ($client, array $f, array $foreign, \Closure $native): void {
			$policy = Server::get(GrantPolicy::class);
			foreach (['labels', 'edit'] as $operation) { $policy->setGrant($this->uid, 'deck', $operation, true); }
			$config = Server::get(\OCP\IConfig::class);
			$key = \OCA\Mcp\Mcp\Confirmation\ModuleTrustStore::key('deck');
			$mode = ['execution_mode' => 'direct'];
			$create = ['boardId' => $f['boardId'], 'items' => [
				['title' => 'RC4 Aufwand', 'color' => 'aabbcc'], ['title' => 'RC4 Art', 'color' => '123abc'],
			]];
			$baseline = $native();
			$preview = $client->tool('deck_create_labels', $create + $mode);
			self::assertTrue($preview->ok());
			self::assertTrue($preview->structured()['requiresConfirmation'] ?? false);
			self::assertSame($baseline, $native());
			try {
				$config->setUserValue($this->uid, 'mcp', $key, json_encode(['version' => 3,
					'generation' => bin2hex(random_bytes(16)), 'enabled' => true], JSON_THROW_ON_ERROR));
				$batch = $client->tool('deck_create_labels', $create + $mode);
				self::assertTrue($batch->ok());
				self::assertSame(2, $batch->json()['verifiedCount'] ?? null);
				$catalog = array_column($native()[0]['labels'], null, 'title');
				$first = (int)$catalog['RC4 Aufwand']['id'];
				$second = (int)$catalog['RC4 Art']['id'];
				self::assertSame('aabbcc', strtolower($catalog['RC4 Aufwand']['color']));
				self::assertSame('123abc', strtolower($catalog['RC4 Art']['color']));
				$before = $native();
				OAuthRefusal::tool($client->tool('deck_create_labels', $create + $mode));
				self::assertSame($before, $native());
				$classify = ['items' => [
					['cardId' => $f['cardId'], 'add' => [$first, $second]],
					['cardId' => $f['peerId'], 'add' => [$second]],
				]];
				$foreignBatch = ['items' => [$classify['items'][0], ['cardId' => $foreign['cardId'], 'add' => [$foreign['keepLabelId']]]]];
				OAuthRefusal::tool($client->tool('deck_classify_cards', $foreignBatch + $mode));
				self::assertSame($before, $native(), 'A foreign item must refuse the entire preflight before any write.');
				$done = $client->tool('deck_classify_cards', $classify + $mode);
				self::assertTrue($done->ok());
				self::assertSame(2, $done->json()['verifiedCount'] ?? null);
				$assigned = $native()[0]['labelsAssigned'];
				$ids = static function (int $card) use ($assigned): array {
					$ids = array_map('intval', array_column(array_filter($assigned, static fn ($row) => (int)$row['card_id'] === $card), 'label_id'));
					sort($ids);
					return $ids;
				};
				$expected = [(int)$f['keepLabelId'], $first, $second]; sort($expected);
				self::assertSame($expected, $ids((int)$f['cardId']));
				$expected = [(int)$f['keepLabelId'], $second]; sort($expected);
				self::assertSame($expected, $ids((int)$f['peerId']));
				self::assertSame($baseline[1], $native()[1]);
				$config->deleteUserValue($this->uid, 'mcp', $key);
				$before = $native();
				$plan = $client->tool('deck_create_labels', ['boardId' => $f['boardId'], 'items' => [['title' => 'No more trust']]] + $mode);
				self::assertTrue($plan->structured()['requiresConfirmation'] ?? false);
				self::assertSame($before, $native());
			} finally {
				$config->deleteUserValue($this->uid, 'mcp', $key);
			}
		});
	}

}
