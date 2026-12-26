<?php

// SPDX-FileCopyrightText: 2026 Nextcloud cookbook contributors
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Cookbook\tests\Unit\Service;

use OCA\Cookbook\Exception\AiImportException;
use OCA\Cookbook\Service\AiTextService;
use OCP\IL10N;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToText;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AiTextServiceTest extends TestCase {
	/** @var IManager|MockObject */
	private $manager;
	private array $logged = [];
	private AiTextService $sut;

	protected function setUp(): void {
		parent::setUp();

		$this->manager = $this->createMock(IManager::class);
		$l = $this->createStub(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		$logger = $this->createStub(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function ($message, $context) {
			$this->logged[] = $message . ' ' . print_r($context, true);
		});

		$this->sut = new AiTextService('alice', $this->manager, $l, $logger);
	}

	private function available(bool $available = true): void {
		$this->manager->method('getAvailableTaskTypes')
			->willReturn($available ? [TextToText::ID => []] : []);
	}

	private function finish(Task $task, int $status, ?array $output): Task {
		$task->setStatus($status);
		$task->setOutput($output);
		return $task;
	}

	public function testAvailability(): void {
		$this->available();
		$this->assertTrue($this->sut->isAvailable());
	}

	public function testUnavailable(): void {
		$this->available(false);
		$this->manager->expects($this->never())->method('runTask');

		$this->assertFalse($this->sut->isAvailable());
		$this->expectException(AiImportException::class);
		$this->sut->generate('secret prompt');
	}

	public function testGenerate(): void {
		$this->available();
		$this->manager->expects($this->once())->method('runTask')
			->willReturnCallback(function (Task $task) {
				$this->assertSame(TextToText::ID, $task->getTaskTypeId());
				$this->assertSame('cookbook', $task->getAppId());
				$this->assertSame('alice', $task->getUserId());
				$this->assertSame(['input' => 'the prompt'], $task->getInput());
				return $this->finish($task, Task::STATUS_SUCCESSFUL, ['output' => 'the answer']);
			});

		$this->assertSame('the answer', $this->sut->generate('the prompt'));
	}

	public static function dpFailures(): array {
		return [
			'exception' => [null, null],
			'failed' => [Task::STATUS_FAILED, null],
			'no output' => [Task::STATUS_SUCCESSFUL, null],
			'empty output' => [Task::STATUS_SUCCESSFUL, ['output' => '']],
		];
	}

	/** @dataProvider dpFailures */
	public function testFailures(?int $status, ?array $output): void {
		$this->available();
		$this->manager->method('runTask')->willReturnCallback(function (Task $task) use ($status, $output) {
			if ($status === null) {
				throw new \RuntimeException('boom secret prompt');
			}
			return $this->finish($task, $status, $output);
		});

		try {
			$this->sut->generate('secret prompt');
			$this->fail('No exception thrown');
		} catch (AiImportException $ex) {
			$this->assertSame('The AI step of the import failed.', $ex->getMessage());
		}

		$this->assertCount(1, $this->logged);
		$this->assertStringNotContainsString('secret prompt', $this->logged[0]);
	}
}
