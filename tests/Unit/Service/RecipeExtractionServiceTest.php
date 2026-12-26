<?php

// SPDX-FileCopyrightText: 2026 Nextcloud cookbook contributors
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Cookbook\tests\Unit\Service;

use OCA\Cookbook\Exception\AiImportException;
use OCA\Cookbook\Exception\HtmlParsingException;
use OCA\Cookbook\Helper\HTMLParser\AiRecipeParser;
use OCA\Cookbook\Helper\HTMLParser\HttpJsonLdParser;
use OCA\Cookbook\Helper\HTMLParser\HttpMicrodataParser;
use OCA\Cookbook\Helper\UserConfigHelper;
use OCA\Cookbook\Service\AiTextService;
use OCA\Cookbook\Service\RecipeExtractionService;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RecipeExtractionServiceTest extends TestCase {
	/**
	 * @var IL10N
	 */
	private $l;

	protected function setUp(): void {
		parent::setUp();

		$this->l = $this->createStub(IL10N::class);
	}

	/**
	 * @dataProvider dataProvider
	 * @param bool $jsonSuccess
	 * @param bool $microdataSuccess
	 * @param bool $exceptionExpected
	 */
	public function testParsingDelegation($jsonSuccess, $microdataSuccess, $exceptionExpected): void {
		/** @var HttpJsonLdParser|MockObject $jsonParser */
		$jsonParser = $this->createMock(HttpJsonLdParser::class);
		/** @var HttpMicrodataParser|MockObject $microdataParser */
		$microdataParser = $this->createMock(HttpMicrodataParser::class);

		$document = $this->createStub(\DOMDocument::class);
		$expectedObject = [new \stdClass()];

		if ($jsonSuccess) {
			$jsonParser->expects($this->once())
				->method('parse')
				->with($document)
				->willReturn($expectedObject);

			$microdataParser->expects($this->never())->method('parse');
		} else {
			$jsonParser->expects($this->once())
				->method('parse')
				->with($document)
				->willThrowException(new HtmlParsingException());

			if ($microdataSuccess) {
				$microdataParser->expects($this->once())
					->method('parse')
					->with($document)
					->willReturn($expectedObject);
			} else {
				$microdataParser->expects($this->once())
					->method('parse')
					->with($document)
					->willThrowException(new HtmlParsingException());
			}
		}

		$logger = $this->createStub(LoggerInterface::class);
		$sut = new RecipeExtractionService(
			$jsonParser,
			$microdataParser,
			$this->createStub(AiRecipeParser::class),
			$this->createStub(AiTextService::class),
			$this->createStub(UserConfigHelper::class),
			$this->l,
			$logger
		);

		try {
			$ret = $sut->parse($document);

			$this->assertEquals($expectedObject, $ret);
		} catch (HtmlParsingException $ex) {
			$this->assertTrue($exceptionExpected);
		}
	}

	/** Build the service where JSON-LD finds $schema (or nothing) and microdata finds nothing */
	private function aiService(AiRecipeParser $ai, bool $enabled, ?array $schema = null, bool $available = true): RecipeExtractionService {
		$textService = $this->createStub(AiTextService::class);
		$textService->method('isAvailable')->willReturn($available);
		$json = $this->createStub(HttpJsonLdParser::class);
		if ($schema === null) {
			$json->method('parse')->willThrowException(new HtmlParsingException());
		} else {
			$json->method('parse')->willReturn($schema);
		}
		$microdata = $this->createStub(HttpMicrodataParser::class);
		$microdata->method('parse')->willThrowException(new HtmlParsingException());
		$config = $this->createStub(UserConfigHelper::class);
		$config->method('getAiImport')->willReturn($enabled);
		$l = $this->createStub(IL10N::class);
		$l->method('t')->willReturnArgument(0);

		return new RecipeExtractionService($json, $microdata, $ai, $textService, $config, $l, $this->createStub(LoggerInterface::class));
	}

	public function testAiNotCalledWithoutProvider(): void {
		$ai = $this->createMock(AiRecipeParser::class);
		$ai->expects($this->never())->method('parse');

		$this->expectException(HtmlParsingException::class);
		$this->expectExceptionMessage('No parser found for the given import.');
		$this->aiService($ai, true, null, false)->parse(new \DOMDocument());
	}

	public function testAiNotCalledWhenSettingOff(): void {
		$ai = $this->createMock(AiRecipeParser::class);
		$ai->expects($this->never())->method('parse');

		$this->expectException(HtmlParsingException::class);
		$this->expectExceptionMessage('No parser found for the given import.');
		$this->aiService($ai, false)->parse(new \DOMDocument());
	}

	public function testAiNotCalledWhenSchemaFound(): void {
		$ai = $this->createMock(AiRecipeParser::class);
		$ai->expects($this->never())->method('parse');

		$this->assertSame(['name' => 'x'], $this->aiService($ai, true, ['name' => 'x'])->parse(new \DOMDocument()));
	}

	public function testAiFallback(): void {
		$ai = $this->createMock(AiRecipeParser::class);
		$ai->expects($this->once())->method('parse')->willReturn(['name' => 'y']);

		$this->assertSame(['name' => 'y'], $this->aiService($ai, true)->parse(new \DOMDocument()));
	}

	public function testAiFailureMessageIsShown(): void {
		$ai = $this->createStub(AiRecipeParser::class);
		$ai->method('parse')->willThrowException(new AiImportException('The page is too long for the AI import.'));

		$this->expectException(HtmlParsingException::class);
		$this->expectExceptionMessage('The page is too long for the AI import.');
		$this->aiService($ai, true)->parse(new \DOMDocument());
	}

	public function testAiFindsNoRecipe(): void {
		$ai = $this->createStub(AiRecipeParser::class);
		$ai->method('parse')->willThrowException(new HtmlParsingException('nothing'));

		$this->expectException(HtmlParsingException::class);
		$this->expectExceptionMessage('No parser found for the given import.');
		$this->aiService($ai, true)->parse(new \DOMDocument());
	}

	public static function dataProvider() {
		return [
			[true, false, false],
			[false, true, false],
			[false, false, true],
		];
	}
}
