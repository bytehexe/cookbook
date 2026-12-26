<?php

// SPDX-FileCopyrightText: 2026 Nextcloud cookbook contributors
//
// SPDX-License-Identifier: AGPL-3.0-only OR AGPL-3.0-or-later

namespace OCA\Cookbook\Service;

use OCA\Cookbook\Exception\AiImportException;
use OCA\Cookbook\Exception\HtmlParsingException;
use OCA\Cookbook\Helper\HTMLParser\AiRecipeParser;
use OCA\Cookbook\Helper\HTMLParser\HttpJsonLdParser;
use OCA\Cookbook\Helper\HTMLParser\HttpMicrodataParser;
use OCA\Cookbook\Helper\UserConfigHelper;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

class RecipeExtractionService {
	/**
	 * @var array
	 */
	private $parsers;

	/**
	 * @var IL10N
	 */
	private $l;

	private LoggerInterface $logger;

	public function __construct(
		HttpJsonLdParser $jsonParser,
		HttpMicrodataParser $microdataParser,
		private AiRecipeParser $aiParser,
		private AiTextService $aiTextService,
		private UserConfigHelper $userConfigHelper,
		IL10N $l10n,
		LoggerInterface $logger,
	) {
		$this->parsers = [$jsonParser, $microdataParser];
		$this->l = $l10n;
		$this->logger = $logger;
	}

	/**
	 * Parse a DOM document using all registered parsers
	 *
	 * @param \DOMDocument $document The document to parse
	 * @throws HtmlParsingException If no parser was able to successfully parse the document
	 * @return array The data as returned from the parser
	 */
	public function parse(\DOMDocument $document): array {
		$failures = [];

		foreach ($this->parsers as $parser) {
			try {
				return $parser->parse($document);
			} catch (HtmlParsingException $ex) {
				$failures[] = "{$parser->getName()}: {$ex->getMessage()}";
			}
		}

		if ($this->userConfigHelper->getAiImport() && $this->aiTextService->isAvailable()) {
			try {
				return $this->aiParser->parse($document);
			} catch (HtmlParsingException $ex) {
				$failures[] = "{$this->aiParser->getName()}: {$ex->getMessage()}";
			} catch (AiImportException $ex) {
				throw new HtmlParsingException($ex->getMessage(), 0, $ex);
			}
		}

		$detail = implode('; ', $failures);
		$this->logger->warning('All parsers failed. Details: {detail}', ['detail' => $detail]);
		throw new HtmlParsingException($this->l->t('No parser found for the given import.'));
	}
}
