<?php

// SPDX-FileCopyrightText: 2026 Nextcloud cookbook contributors
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Cookbook\Service;

use OCA\Cookbook\AppInfo\Application;
use OCA\Cookbook\Exception\AiImportException;
use OCP\IL10N;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToText;
use Psr\Log\LoggerInterface;

/**
 * Ask the language model provided by Nextcloud.
 */
class AiTextService {
	public function __construct(
		private ?string $UserId,
		private IManager $manager,
		private IL10N $l,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Check if the administrator has set up a provider for text tasks
	 */
	public function isAvailable(): bool {
		return array_key_exists(TextToText::ID, $this->manager->getAvailableTaskTypes());
	}

	/**
	 * @return string The answer of the model to the prompt
	 * @throws AiImportException If no answer could be obtained
	 */
	public function generate(string $prompt): string {
		if (!$this->isAvailable()) {
			throw $this->failure('no provider for text tasks');
		}

		try {
			// Psalm cannot read the constructor of Task, which uses readonly properties.
			/** @psalm-suppress TooManyArguments */
			$task = $this->manager->runTask(
				new Task(TextToText::ID, ['input' => $prompt], Application::APP_ID, $this->UserId)
			);
		} catch (\Throwable $ex) {
			// The exception message might quote the prompt, so only its class is logged.
			throw $this->failure(get_class($ex));
		}

		$output = $task->getOutput()['output'] ?? null;
		if ($task->getStatus() !== Task::STATUS_SUCCESSFUL || !is_string($output) || $output === '') {
			throw $this->failure('task ' . ($task->getId() ?? '?') . ' ended with status ' . $task->getStatus());
		}

		return $output;
	}

	private function failure(string $reason): AiImportException {
		$this->logger->warning('AI import failed: {reason}', ['reason' => $reason]);

		return new AiImportException($this->l->t('The AI step of the import failed.'));
	}
}
