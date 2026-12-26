<?php

// SPDX-FileCopyrightText: 2026 Nextcloud cookbook contributors
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Cookbook\Helper\AiImport;

/**
 * Turn an HTML page into the readable lines of text a language model can point at.
 *
 * The first line is the page title. Headings are prefixed by "## " and list items by "- ".
 */
class PageTextExtractor {
	private const DROP_TAGS = ['script', 'style', 'noscript', 'template', 'svg', 'iframe', 'button', 'input', 'select', 'textarea', 'nav', 'footer', 'aside'];
	private const NOISE = '/(^|[-_ ])(comments?|sidebar|related|newsletter|cookie|consent|share|social|advert|ads?|breadcrumbs?)($|[-_ ])/i';
	private const COMMENTS = '/(^|[-_ ])comments?($|[-_ ])/i';
	/** Classes such as "has-comments" describe a page instead of marking its comments */
	private const COMMENT_STATE = '/(^|[-_ ])(has|with|no|allow)[-_]comments?|comments?[-_](open|closed|enabled|allowed)/i';
	private const BLOCKS = [
		'p', 'div', 'section', 'article', 'main', 'header', 'ul', 'ol', 'table', 'caption', 'tr', 'br', 'hr',
		'dl', 'dt', 'dd', 'form', 'fieldset', 'legend', 'label', 'figure', 'figcaption', 'blockquote', 'pre',
		'address', 'details', 'summary',
	];
	private const HEADING = '/^h[1-6]$/';

	/**
	 * @return string[] The lines of the page, empty if the page has no text
	 */
	public function getLines(\DOMDocument $document): array {
		if ($document->documentElement === null) {
			return [];
		}

		/** @var \DOMDocument $copy */
		$copy = $document->cloneNode(true);
		$xpath = new \DOMXPath($copy);

		$title = $this->getTitle($xpath);
		$this->removeNoise($xpath);

		$body = $xpath->query('//body')->item(0);
		if ($body === null) {
			return [];
		}
		$text = '';
		$this->render($xpath->query('//main')->item(0) ?? $body, $text);

		$lines = [];
		foreach (explode("\n", $text) as $line) {
			$line = trim(preg_replace('/ +/', ' ', $line) ?? '');
			if ($line !== '' && $line !== '-' && $line !== '##') {
				$lines[] = $line;
			}
		}

		if ($lines !== [] && $title !== '') {
			array_unshift($lines, $title);
		}

		return $lines;
	}

	/**
	 * @return string The URL of the preview image of the page, or an empty string
	 */
	public function getImage(\DOMDocument $document): string {
		$meta = (new \DOMXPath($document))->query('//meta[@property="og:image"]/@content')->item(0);

		return $meta === null ? '' : trim($meta->nodeValue ?? '');
	}

	private function getTitle(\DOMXPath $xpath): string {
		$heading = $xpath->query('//h1')->item(0) ?? $xpath->query('//title')->item(0);

		if ($heading === null) {
			return '';
		}
		$text = '';
		$this->render($heading, $text);

		return $this->collapse($text);
	}

	private function collapse(string $text): string {
		return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
	}

	private function removeNoise(\DOMXPath $xpath): void {
		foreach (iterator_to_array($xpath->query('//' . implode('|//', self::DROP_TAGS))) as $node) {
			$node->parentNode?->removeChild($node);
		}

		$total = mb_strlen($xpath->document->documentElement->textContent);
		foreach (iterator_to_array($xpath->query('//*[@class or @id]')) as $node) {
			/** @var \DOMElement $node */
			if (in_array($node->nodeName, ['html', 'body', 'main', 'article'], true)) {
				continue;
			}

			$label = trim($node->getAttribute('class') . ' ' . $node->getAttribute('id'));
			if (preg_match(self::NOISE, $label) !== 1) {
				continue;
			}
			// Comments can be longer than the recipe, so their size says nothing.
			$isComments = preg_match(self::COMMENTS, $label) === 1
				&& preg_match(self::COMMENT_STATE, $label) !== 1
				&& $xpath->query('.//h1|.//main', $node)->length === 0;
			// A wrapper such as "has-sidebar" can hold the whole page, so large blocks stay.
			if ($isComments || mb_strlen($node->textContent) < $total / 2) {
				$node->parentNode?->removeChild($node);
			}
		}
	}

	/**
	 * Append the text of a node to the output.
	 *
	 * @param bool $atBoundary Whether an element started or ended since the last text
	 * @param bool $isPreformatted Whether line breaks in the text are meaningful
	 */
	private function render(\DOMNode $node, string &$out, bool &$atBoundary = false, bool $isPreformatted = false): void {
		foreach ($node->childNodes as $child) {
			if ($child instanceof \DOMText) {
				$text = preg_replace($isPreformatted ? '/[^\S\n]+/u' : '/\s+/u', ' ', $child->data) ?? '';
				if ($text === '') {
					continue;
				}
				// Numbers from different elements must not merge: "1" and "1/2" are not "11/2".
				if ($atBoundary && preg_match('/^\d/', $text) === 1 && preg_match('/\d$/', $out) === 1) {
					$out .= ' ';
				}
				$out .= $text;
				$atBoundary = false;
				continue;
			}
			if (!$child instanceof \DOMElement) {
				continue;
			}

			$name = $child->nodeName;
			$isHeading = preg_match(self::HEADING, $name) === 1;
			$isBlock = $isHeading || $name === 'li' || in_array($name, self::BLOCKS, true);
			if ($isHeading) {
				$out .= "\n## ";
			} elseif ($name === 'li') {
				$out .= "\n- ";
			} elseif ($isBlock) {
				$out .= "\n";
			} elseif ($name === 'td' || $name === 'th') {
				$out .= ' ';
			} elseif ($this->isDenominator($child)) {
				$out = rtrim($out) . '/';
			}

			$atBoundary = true;
			$this->render($child, $out, $atBoundary, $isPreformatted || $name === 'pre');
			$atBoundary = true;

			if ($isBlock) {
				$out .= "\n";
			}
		}
	}

	/**
	 * Whether the element is the lower part of a fraction that is written without a slash
	 */
	private function isDenominator(\DOMElement $element): bool {
		if ($element->parentNode?->nodeName === 'mfrac') {
			// MathML is often indented, so whitespace may separate the two parts.
			return $element->previousElementSibling !== null;
		}

		$previous = $element->previousSibling;

		return $element->nodeName === 'sub' && $previous instanceof \DOMElement && $previous->nodeName === 'sup'
			&& preg_match('/^\s*\d+\s*$/', $previous->textContent) === 1
			&& preg_match('/^\s*\d+\s*$/', $element->textContent) === 1;
	}
}
