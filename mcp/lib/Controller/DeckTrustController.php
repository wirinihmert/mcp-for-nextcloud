<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Controller;

use OCA\Mcp\Mcp\Confirmation\ModuleTrustStore;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/** Admin and CSRF-protected collaboration settings; not an MCP or personal tool. */
final class DeckTrustController extends Controller {
	public function __construct(string $appName, IRequest $request, private ModuleTrustStore $store,
		private IUserManager $users, private LoggerInterface $logger) {
		parent::__construct($appName, $request);
	}

	public function show(): JSONResponse {
		try {
			[$uid, $module] = $this->target();
			return new JSONResponse(['uid' => $uid, 'module' => $module, 'version' => ModuleTrustStore::VERSION] + $this->store->read($uid, $module));
		} catch (\InvalidArgumentException) { return self::failure('invalid_request', 400); }
		catch (\Throwable) { return self::failure('unavailable', 503); }
	}

	public function update(): JSONResponse {
		$revision = $this->request->getParam('revision');
		$enabled = $this->request->getParam('enabled');
		if ($this->request->getParam('version') !== ModuleTrustStore::VERSION || !is_string($revision) || !preg_match('/\A[0-9a-f]{64}\z/', $revision) || !is_bool($enabled)) {
			return self::failure('invalid_request', 400);
		}
		try {
			[$uid, $module] = $this->target();
			$state = $this->store->replace($uid, $module, $revision, $enabled, function () use ($uid, $module, $enabled): void {
				if ($enabled) {
					$this->target();
					$this->logger->warning('WIR MCP collaboration enabled request', ['app' => 'mcp', 'uid' => $uid, 'module' => $module, 'version' => ModuleTrustStore::VERSION]);
				}
			});
			if (!$enabled) {
				try { $this->logger->warning('WIR MCP collaboration disabled', ['app' => 'mcp', 'uid' => $uid, 'module' => $module, 'version' => ModuleTrustStore::VERSION]); } catch (\Throwable) {}
			}
			return new JSONResponse(['uid' => $uid, 'module' => $module, 'version' => ModuleTrustStore::VERSION] + $state);
		} catch (\InvalidArgumentException) { return self::failure('invalid_request', 400); }
		catch (\DomainException) { return self::failure('conflict', 409); }
		catch (\Throwable) { return self::failure('unavailable', 503); }
	}

	private function target(): array {
		$uid = $this->request->getParam('uid');
		$module = $this->request->getParam('module');
		if (!is_string($uid) || $uid === '' || (!is_string($module) || !ModuleTrustStore::supports($module))
			|| $this->users->get($uid)?->getUID() !== $uid) {
			throw new \InvalidArgumentException('Invalid target');
		}
		return [$uid, $module];
	}

	private static function failure(string $error, int $status): JSONResponse {
		return new JSONResponse(['error' => $error], $status);
	}
}

