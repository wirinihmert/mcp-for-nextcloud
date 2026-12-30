<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Controller;

use OCA\Mcp\Modules\Deck\Trust\{DeckTrustRule, DeckTrustStore};
use OCA\Mcp\OAuth\Storage\ListedGrantIdentity;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** Admin and CSRF-protected settings only; not exposed as MCP tools or personal settings. */
final class DeckTrustController extends Controller {
	public function __construct(string $appName, IRequest $request, private DeckTrustStore $store,
		private ListedGrantIdentity $grants, private ITimeFactory $time, private LoggerInterface $logger) {
		parent::__construct($appName, $request);
	}

	public function show(): JSONResponse {
		try { return new JSONResponse($this->store->read()); }
		catch (\Throwable) { return self::failure('unavailable', 503); }
	}

	public function update(): JSONResponse {
		$revision = $this->request->getParam('revision');
		$mode = $this->request->getParam('mode');
		$data = $this->request->getParam('rule');
		if (!is_string($revision) || !preg_match('/\A[0-9a-f]{64}\z/', $revision) || !in_array($mode, ['off', 'deck'], true)) {
			return self::failure('invalid_request', 400);
		}
		try {
			$rule = $mode === 'deck' && is_array($data) ? DeckTrustRule::parse(json_encode($data, JSON_THROW_ON_ERROR)) : null;
			if (($mode === 'deck' && $rule === null) || ($mode === 'off' && $data !== null)) {
				return self::failure('invalid_request', 400);
			}
			$state = $this->store->replace($revision, function () use ($rule): ?DeckTrustRule {
				if ($rule !== null) {
					$identity = $this->grants->find($rule->connection->grantId, $this->time->getTime());
					if ($identity === null || !$rule->connection->matches($identity)) { throw new \DomainException('Connection changed'); }
					// Audit explicit setting changes without card contents or secrets. Failure prevents enabling.
					$this->logger->warning('WIR MCP Deck standing authorization configuration requested', ['app' => 'mcp', 'uid' => $identity->userId,
						'grant' => $identity->grantId, 'board' => $rule->boardId, 'tools' => $rule->tools]);
				}
				return $rule;
			});
			if ($rule === null) {
				// Logging must never obstruct disabling the rule.
				try { $this->logger->warning('WIR MCP Deck standing authorization disabled', ['app' => 'mcp']); } catch (\Throwable) {}
			}
			return new JSONResponse($state);
		} catch (\DomainException) {
			return self::failure('conflict', 409);
		} catch (\JsonException) {
			return self::failure('invalid_request', 400);
		} catch (\Throwable) {
			return self::failure('unavailable', 503);
		}
	}

	private static function failure(string $error, int $status): JSONResponse {
		return new JSONResponse(['error' => $error], $status);
	}
}
