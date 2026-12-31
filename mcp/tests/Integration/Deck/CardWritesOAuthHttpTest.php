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

/** Four card writes, with fresh native content/identity/trash and private-owner observations. */
#[Group('deck')]
final class CardWritesOAuthHttpTest extends OAuthDeckTestCase {
	/** Real HTTP OAuth and native state: a received editable board is not a separate trust scope. */
	public function testDirectCollaborationOnOwnedSharedAndReceivedBoards(): void {
		$this->withDeck(function ($client, array $f, array $foreign, \Closure $native, \OCA\Mcp\Tests\Integration\Support\OAuthConsentSession $session): void {
			$policy = Server::get(GrantPolicy::class);
			foreach (['create', 'edit', 'move'] as $operation) {
				$policy->setGrant($this->uid, 'deck', $operation, true);
			}
			$config = Server::get(\OCP\IConfig::class);
			$legacyKey = \OCA\Mcp\Modules\Deck\Trust\DeckTrustStore::KEY;
			$key = \OCA\Mcp\Mcp\Confirmation\ModuleTrustStore::key('deck');
			$other = (string)$native()[1]['boards'][$foreign['boardId']]['owner'];
			$mode = ['execution_mode' => 'direct'];
			$create = ['stackId' => $foreign['stackId'], 'title' => 'Direct received board'];
			try {
				// Disposable account: no dependency on the administrative actor's cookie session or lock backend.
				$config->setUserValue($this->uid, 'mcp', $legacyKey, json_encode(['version' => 2,
					'generation' => bin2hex(random_bytes(16)), 'enabled' => true], JSON_THROW_ON_ERROR));
				$before = $native();
				$legacy = $client->tool('deck_create_card', ['stackId' => $f['stackId'], 'title' => 'Legacy scope must not widen'] + $mode);
				self::assertTrue($legacy->ok());
				self::assertTrue($legacy->structured()['requiresConfirmation'] ?? false);
				self::assertSame($before, $native());
				$config->setUserValue($this->uid, 'mcp', $key, json_encode(['version' => 3,
					'generation' => bin2hex(random_bytes(16)), 'enabled' => true], JSON_THROW_ON_ERROR));
				$before = $native();
				OAuthRefusal::tool($client->tool('deck_create_card', $create + $mode));
				self::assertSame($before, $native());
				$readOnly = DeckFixture::run($other, 'oauth-owned-scope-seed', ['boardId' => $foreign['emptyBoardId']]);
				DeckFixture::run($other, 'oauth-owned-share-read', ['boardId' => $readOnly['boardId'], 'with' => $this->uid]);
				$before = $native();
				OAuthRefusal::tool($client->tool('deck_create_card', ['stackId' => $readOnly['stackId'], 'title' => 'Must not write'] + $mode));
				self::assertSame($before, $native());
				DeckFixture::run($this->uid, 'oauth-owned-share-read', ['boardId' => $f['boardId'], 'with' => $other]);
				DeckFixture::run($other, 'oauth-owned-share-edit', ['boardId' => $foreign['boardId'], 'with' => $this->uid]);
				$own = $client->tool('deck_create_card', ['stackId' => $f['stackId'], 'title' => 'Direct shared own board'] + $mode);
				self::assertTrue($own->ok());
				self::assertSame('direct', $own->json()['authorizationMode'] ?? null);
				$received = $client->tool('deck_create_card', $create + $mode);
				self::assertTrue($received->ok());
				self::assertSame('direct', $received->json()['authorizationMode'] ?? null);
				$id = (int)$received->json()['id'];
				$card = $native()[1]['cards'][$id];
				self::assertSame($this->uid, $card['owner']);
				// Obtain another real OAuth grant without changing the user collaboration setting.
				$connectionIds = function () use ($session): array {
					$reply = $session->request('GET', \OCA\Mcp\Tests\Integration\Support\Http::BASE . '/index.php/apps/mcp/api/my/connections',
						null, ['requesttoken: ' . $session->csrf()]);
					self::assertSame(200, $reply['status']);
					return array_column(json_decode($reply['body'], true, flags: JSON_THROW_ON_ERROR)['connections'], 'id');
				};
				$firstIds = $connectionIds();
				$second = $session->mcp($session->reauthorize());
				self::assertCount(1, array_diff($connectionIds(), $firstIds));
				$edited = $second->tool('deck_edit_card', ['cardId' => $id,
					'description' => 'Direct title and text', 'lastModified' => (int)$card['last_modified']] + $mode);
				self::assertTrue($edited->ok());
				self::assertSame('direct', $edited->json()['authorizationMode'] ?? null);
				$card = $native()[1]['cards'][$id];
				self::assertSame('Direct title and text', $card['description']);
				$moved = $second->tool('deck_move_card', ['cardId' => $id, 'stackId' => $foreign['targetStackId'],
					'expectedStackId' => $foreign['stackId'], 'lastModified' => (int)$card['last_modified']] + $mode);
				self::assertTrue($moved->ok());
				self::assertSame('direct', $moved->json()['authorizationMode'] ?? null);
				self::assertSame((int)$foreign['targetStackId'], (int)$native()[1]['cards'][$id]['stack_id']);
				$config->deleteUserValue($this->uid, 'mcp', $key);
				$before = $native();
				$plan = $second->tool('deck_create_card', $create + $mode);
				self::assertTrue($plan->ok());
				self::assertTrue($plan->structured()['requiresConfirmation'] ?? false);
				self::assertSame($before, $native());
			} finally {
				$config->deleteUserValue($this->uid, 'mcp', $key);
				$config->deleteUserValue($this->uid, 'mcp', $legacyKey);
			}
		});
	}

	/** Native card color is covered by create/edit grants, and omission preserves it. */
	public function testTrustedCardColorSetPreserveAndClear(): void {
		$this->withDeck(function ($client, array $f, array $foreign, \Closure $native): void {
			$policy = Server::get(GrantPolicy::class);
			foreach (['create', 'edit'] as $operation) { $policy->setGrant($this->uid, 'deck', $operation, true); }
			$config = Server::get(\OCP\IConfig::class);
			$key = \OCA\Mcp\Mcp\Confirmation\ModuleTrustStore::key('deck');
			$mode = ['execution_mode' => 'direct'];
			$create = ['stackId' => $f['stackId'], 'title' => 'RC4 native color', 'color' => '#aabbcc'];
			try {
				$config->setUserValue($this->uid, 'mcp', $key, json_encode(['version' => 3,
					'generation' => bin2hex(random_bytes(16)), 'enabled' => true], JSON_THROW_ON_ERROR));
				$before = $native();
				if (!array_key_exists('color', $before[0]['cards'][$f['cardId']])) {
					OAuthRefusal::tool($client->tool('deck_create_card', $create + $mode));
					self::assertSame($before, $native());
					return;
				}
				$created = $client->tool('deck_create_card', $create + $mode);
				self::assertTrue($created->ok());
				self::assertTrue($created->json()['colorVerified'] ?? false);
				$id = (int)$created->json()['id'];
				self::assertSame('aabbcc', strtolower($native()[0]['cards'][$id]['color']));
				$edit = $client->tool('deck_edit_card', ['cardId' => $id, 'color' => '112233'] + $mode);
				self::assertTrue($edit->ok());
				self::assertTrue($edit->json()['colorVerified'] ?? false);
				self::assertSame('112233', strtolower($native()[0]['cards'][$id]['color']));
				$preserve = $client->tool('deck_edit_card', ['cardId' => $id, 'title' => 'Preserve color'] + $mode);
				self::assertTrue($preserve->ok());
				self::assertSame('112233', strtolower($native()[0]['cards'][$id]['color']));
				$clear = $client->tool('deck_edit_card', ['cardId' => $id, 'color' => null] + $mode);
				self::assertTrue($clear->ok());
				self::assertTrue($clear->json()['colorVerified'] ?? false);
				self::assertNull($native()[0]['cards'][$id]['color']);
				$before = $native();
				OAuthRefusal::tool($client->tool('deck_edit_card', ['cardId' => $foreign['cardId'], 'color' => '123456'] + $mode));
				self::assertSame($before, $native());
			} finally {
				$config->deleteUserValue($this->uid, 'mcp', $key);
			}
		});
	}

	/** @return void Create, edit, move and delete remain distinct confirmed effects, with stale/foreign refusals. */
	public function testOAuthCardLifecycleRetainsIdentityAndUnrelatedNativeRelations(): void {
		$this->withDeck(function ($client, array $f, array $foreign, \Closure $native): void {
			$baseline = $native();
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$created = $flow->confirm('deck_create_card', ['stackId' => $f['stackId'], 'title' => 'Q3 OAuth card',
				'description' => 'Initial OAuth description'], 'deck', 'create', $native);
			$id = (int)$created->json()['id'];
			$own = $native()[0];
			self::assertCount(count($baseline[0]['cards']) + 1, $own['cards']);
			self::assertArrayNotHasKey($id, $baseline[0]['cards']);
			self::assertSame('Q3 OAuth card', $own['cards'][$id]['title']);
			self::assertSame($this->uid, $own['cards'][$id]['owner']);
			self::assertSame('Initial OAuth description', $own['cards'][$id]['description']);
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'deck', 'edit', true);
			$state = $native();
			OAuthRefusal::tool($client->tool('deck_edit_card', ['cardId' => $id, 'description' => 'Refused', 'lastModified' => 0, 'confirm' => true]));
			self::assertSame($state, $native());
			OAuthRefusal::tool($client->tool('deck_edit_card', ['cardId' => $foreign['cardId'], 'description' => 'Refused', 'confirm' => true, 'confirm_shared' => true]));
			self::assertSame($state, $native());
			$flow->confirm('deck_edit_card', ['cardId' => $id, 'description' => 'Revised OAuth description',
				'lastModified' => (int)$own['cards'][$id]['last_modified']], 'deck', 'edit', $native);
			$edited = $native()[0]['cards'][$id];
			self::assertSame('Q3 OAuth card', $edited['title']);
			self::assertSame('Revised OAuth description', $edited['description']);
			$flow->confirm('deck_move_card', ['cardId' => $id, 'stackId' => $f['targetStackId'], 'order' => 1], 'deck', 'move', $native);
			$moved = $native()[0]['cards'][$id];
			self::assertSame((int)$f['targetStackId'], (int)$moved['stack_id']);
			foreach (['id', 'owner', 'title', 'description', 'duedate', 'done', 'archived'] as $field) {
				self::assertSame($edited[$field], $moved[$field]);
			}
			$flow->confirm('deck_delete_card', ['cardId' => $id], 'deck', 'delete', $native);
			$after = $native();
			self::assertGreaterThan(0, (int)$after[0]['cards'][$id]['deleted_at']);
			self::assertSame('Revised OAuth description', $after[0]['cards'][$id]['description'], 'Native soft trash retains the intended card bytes');
			self::assertSame($baseline[0]['labelsAssigned'], $after[0]['labelsAssigned']);
			self::assertSame($baseline[0]['dependencies'], $after[0]['dependencies']);
			self::assertSame($baseline[1], $after[1]);
		});
	}
}
