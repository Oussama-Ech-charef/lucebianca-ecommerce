<?php

declare(strict_types=1);

/**
 * Minimal, dependency-free inspector for the invoice PDFs produced by TCPDF.
 *
 * The test environment intentionally has no PDF library (and no GD/Imagick),
 * so the suites inspect the document's plain object dictionary and inflate
 * the page content streams with PHP's bundled zlib support. It is a test
 * helper, not a general-purpose PDF parser: it understands exactly the
 * subset TCPDF emits for the invoice (Type0 fonts, ToUnicode maps, identity
 * UTF-16BE text literals, one JPEG-like PNG image XObject).
 */
final class InvoicePdfInspector
{
    /** @return int Number of page objects in the document. */
    public static function pageCount(string $pdf): int
    {
        return (int) preg_match_all('~/Type\s*/Page[^s]~', $pdf);
    }

    /** @return bool Whether the named font is embedded (subset prefix allowed). */
    public static function hasFont(string $pdf, string $name): bool
    {
        return preg_match(
            '~/BaseFont\s*/[A-Z]{6}\+' . preg_quote($name, '~') . '\b~',
            $pdf
        ) === 1;
    }

    /** @return bool Whether the document carries a ToUnicode map. */
    public static function hasToUnicode(string $pdf): bool
    {
        return preg_match('~/ToUnicode\b~', $pdf) === 1;
    }

    /**
     * @return array{width: int, height: int}|null Dimensions of the first
     *         image XObject, or null when the document has no image.
     */
    public static function imageDimensions(string $pdf): ?array
    {
        if (preg_match(
            '~/Subtype\s*/Image\b(?:(?!endobj).)*?/Width\s+(\d+)(?:(?!endobj).)*?/Height\s+(\d+)~s',
            $pdf,
            $matches
        ) !== 1) {
            return null;
        }

        return ['width' => (int) $matches[1], 'height' => (int) $matches[2]];
    }

    /**
     * Extracts the printable text from the content streams.
     *
     * Each PDF text-showing array becomes one line. Arabic shaping has already
     * happened before TCPDF writes the UTF-16BE literals, so callers should
     * assert script/presentation-form presence rather than original codepoints.
     */
    public static function text(string $pdf): string
    {
        $text = '';
        // Only consume the LF before endstream. A preceding CR may be the
        // final byte of the compressed data; zlib tolerates a trailing CR
        // when the PDF delimiter itself uses CRLF.
        if (preg_match_all('/stream\r?\n(.*?)\nendstream/s', $pdf, $streams) === false) {
            return '';
        }

        foreach ($streams[1] as $stream) {
            $decoded = @gzuncompress($stream);
            if ($decoded === false) {
                $decoded = @zlib_decode($stream);
            }
            if ($decoded === false || !str_contains($decoded, 'TJ')) {
                continue;
            }

            if (preg_match_all('/\[(.*?)\]\s*TJ/s', $decoded, $arrays) === false) {
                continue;
            }

            foreach ($arrays[1] as $array) {
                if (preg_match_all('/\((?:\\\\.|[^\\\\)])*\)/s', $array, $literals) === false) {
                    continue;
                }

                $bytes = '';
                foreach ($literals[0] as $literal) {
                    $bytes .= self::unescapeLiteral(substr($literal, 1, -1));
                }
                if ($bytes === '' || strlen($bytes) % 2 !== 0) {
                    continue;
                }

                $line = @mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE');
                if (is_string($line) && $line !== '') {
                    $text .= $line . "\n";
                }
            }
        }

        return $text;
    }

    private static function unescapeLiteral(string $value): string
    {
        return (string) preg_replace_callback(
            '/\\\\([0-7]{1,3}|[nrtbf()\\\\]|\r\n|\r|\n)/',
            static function (array $match): string {
                $escape = $match[1];
                if ($escape !== '' && ctype_digit($escape)) {
                    return chr(octdec($escape) & 0xFF);
                }

                return match ($escape) {
                    'n' => "\n",
                    'r' => "\r",
                    't' => "\t",
                    'b' => "\x08",
                    'f' => "\f",
                    '(', ')', '\\' => $escape,
                    "\r\n", "\r", "\n" => '',
                    default => $escape,
                };
            },
            $value
        );
    }
}
