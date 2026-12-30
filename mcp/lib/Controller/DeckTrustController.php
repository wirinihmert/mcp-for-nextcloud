<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Controller;

use OCA\Mcp\Modules\Deck\Trust\DeckTrustStore;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/** Admin and CSRF-protected collaboration settings; not an MCP or personal tool. */
final class DeckTrustController extends Controller {
	public function __construct(string $appName, IRequest $request, private DeckTrustStore $store,
		private IUserManager $users, private LoggerInterface $logger) {
		parent::__construct($appName, $request);
	}

	public function show(): JSONResponse {
		try {
			$uid = $this->target();
			return new JSONResponse(['uid' => $uid, 'module' => DeckTrustStore::MODULE] + $this->store->read($uid));
		} catch (\InvalidArgumentException) { return self::failure('invalid_request', 400); }
		catch (\Throwable) { return self::failure('unavailable', 503); }
	}

	public function update(): JSONResponse {
		$revision = $this->request->getParam('revision');
		$enabled = $this->request->getParam('enabled');
		if (!is_string($revision) || !preg_match('/\A[0-9a-f]{64}\z/', $revision) || !is_bool($enabled)) {
			return self::failure('invalid_request', 400);
		}
		try {
			$uid = $this->target();
			$state = $this->store->replace($uid, $revision, $enabled, function () use ($uid, $enabled): void {
				if ($enabled) {
					$this->target();
					$this->logger->warning('WIR MCP collaboration enabled request', ['app' => 'mcp', 'uid' => $uid, 'module' => DeckTrustStore::MODULE]);
				}
			});
			if (!$enabled) {
				try { $this->logger->warning('WIR MCP collaboration disabled', ['app' => 'mcp', 'uid' => $uid, 'module' => DeckTrustStore::MODULE]); } catch (\Throwable) {}
			}
			return new JSONResponse(['uid' => $uid, 'module' => DeckTrustStore::MODULE] + $state);
		} catch (\InvalidArgumentException) { return self::failure('invalid_request', 400); }
		catch (\DomainException) { return self::failure('conflict', 409); }
		catch (\Throwable) { return self::failure('unavailable', 503); }
	}

	private function target(): string {
		$uid = $this->request->getParam('uid');
		if (!is_string($uid) || $uid === '' || $this->request->getParam('module') !== DeckTrustStore::MODULE
			|| $this->users->get($uid)?->getUID() !== $uid) {
			throw new \InvalidArgumentException('Invalid target');
		}
		return $uid;
	}

	private static function failure(string $error, int $status): JSONResponse {
		return new JSONResponse(['error' => $error], $status);
	}
}
