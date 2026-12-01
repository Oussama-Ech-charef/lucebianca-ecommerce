<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Wraps invoice copy against real renderer font metrics.
 *
 * The previous character-count wrapper accepted unbroken values as one line
 * and had no idea how wide a glyph would actually print. This helper keeps
 * explicit line breaks, collapses ordinary whitespace, and hard-breaks long
 * uninterrupted values at grapheme-cluster boundaries so names, addresses,
 * and identifier-like SKUs cannot spill into neighbouring columns.
 *
 * Measurement is injected so the layout can be tested without booting a PDF
 * renderer. The production caller supplies the selected font's metric API.
 */
final class InvoiceTextWrapper
{
    /** @var callable(string, string, string, float): float */
    private $measureWidth;

    /**
     * @param callable(string, string, string, float): float $measureWidth
     *        Returns the rendered width of the first argument for the given
     *        font family, style, and point size.
     */
    public function __construct(callable $measureWidth)
    {
        $this->measureWidth = $measureWidth;
    }

    /**
     * Wraps one value and returns printable lines in logical order.
     *
     * Explicit newlines are retained (including blank lines). A zero or
     * negative width returns the value as a single line instead of looping
     * forever; callers always supply a positive content width.
     *
     * @return list<string>
     */
    public function wrap(
        string $text,
        float $maxWidth,
        string $font = '',
        string $style = '',
        float $size = 0.0
    ): array {
        $text = $this->normalize($text);
        if ($text === '') {
            return [''];
        }
        if ($maxWidth <= 0.0) {
            return [$text];
        }

        $lines = [];
        foreach (explode("\n", $text) as $paragraph) {
            foreach ($this->wrapParagraph($paragraph, $maxWidth, $font, $style, $size) as $line) {
                $lines[] = $line;
            }
        }

        return $lines === [] ? [''] : $lines;
    }

    /**
     * Keeps database text printable without discarding multilingual content.
     */
    private function normalize(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $converted = @iconv('UTF-8', 'UTF-8//IGNORE', $text);
            $text = $converted === false ? '' : $converted;
        }

        $text = str_replace(["\r\n", "\r"], "\n", $text);
        // Drop control bytes that TCPDF cannot render, but keep tabs/newlines
        // so the explicit-break contract remains usable.
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
        // Normalise every Unicode horizontal space (including NBSP) while
        // preserving paragraph breaks.
        $text = (string) preg_replace('/[^\S\n]+/u', ' ', $text);
        $text = (string) preg_replace('/ *\n */u', "\n", $text);

        return trim($text, "\n");
    }

    /**
     * @return list<string>
     */
    private function wrapParagraph(
        string $paragraph,
        float $maxWidth,
        string $font,
        string $style,
        float $size
    ): array {
        $paragraph = trim($paragraph);
        if ($paragraph === '') {
            return [''];
        }

        $words = preg_split('/ /u', $paragraph, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return [''];
        }

        $lines = [];
        $line = '';

        foreach ($words as $word) {
            if ($line === '') {
                $line = $this->startWithWord($lines, $word, $maxWidth, $font, $style, $size);
                continue;
            }

            $candidate = $line . ' ' . $word;
            if ($this->fits($candidate, $maxWidth, $font, $style, $size)) {
                $line = $candidate;
                continue;
            }

            $lines[] = $line;
            $line = $this->startWithWord($lines, $word, $maxWidth, $font, $style, $size);
        }

        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines === [] ? [''] : $lines;
    }

    /**
     * Starts a line with a word, emitting any hard-break chunks that cannot
     * share the final line.
     *
     * @param list<string> $lines
     */
    private function startWithWord(
        array &$lines,
        string $word,
        float $maxWidth,
        string $font,
        string $style,
        float $size
    ): string {
        if ($this->fits($word, $maxWidth, $font, $style, $size)) {
            return $word;
        }

        $chunks = $this->splitWord($word, $maxWidth, $font, $style, $size);
        $last = array_pop($chunks);
        foreach ($chunks as $chunk) {
            $lines[] = $chunk;
        }

        return $last ?? '';
    }

    /**
     * Hard-breaks a single value at extended grapheme-cluster boundaries.
     *
     * @return list<string>
     */
    private function splitWord(
        string $word,
        float $maxWidth,
        string $font,
        string $style,
        float $size
    ): array {
        $clusters = $this->clusters($word);
        $chunks = [];
        $chunk = '';

        foreach ($clusters as $cluster) {
            $candidate = $chunk . $cluster;
            if ($chunk !== '' && !$this->fits($candidate, $maxWidth, $font, $style, $size)) {
                $chunks[] = $chunk;
                $chunk = $cluster;
                continue;
            }
            $chunk = $candidate;
        }

        if ($chunk !== '') {
            $chunks[] = $chunk;
        }

        return $chunks === [] ? [$word] : $chunks;
    }

    /**
     * PCRE's \X covers combining marks, ZWJ emoji sequences, and variation
     * selectors, preventing marks from being separated from their base.
     *
     * @return list<string>
     */
    private function clusters(string $word): array
    {
        if (preg_match_all('/\X/u', $word, $matches) === false) {
            return preg_split('//u', $word, -1, PREG_SPLIT_NO_EMPTY) ?: [$word];
        }

        /** @var list<string> $clusters */
        $clusters = $matches[0];

        return $clusters === [] ? [$word] : $clusters;
    }

    private function fits(
        string $text,
        float $maxWidth,
        string $font,
        string $style,
        float $size
    ): bool {
        $width = (float) ($this->measureWidth)($text, $font, $style, $size);

        return $width <= $maxWidth + 0.0001;
    }
}
