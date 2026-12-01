<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;

/**
 * Renders the private A4 delivery invoice.
 *
 * Authorization stays in OrderController: this service only receives an order
 * that the HTTP boundary has already authorized. TCPDF supplies the embedded
 * Unicode fonts, Arabic shaping, and bidi handling that the old hand-built PDF
 * writer lacked; DejaVu fonts ship with TCPDF under their permissive licence.
 *
 * The page geometry deliberately mirrors the previous invoice (A4, an engraved
 * storefront logo, the same content blocks and totals) so this is a rendering
 * replacement rather than a document redesign.
 */
final class InvoicePdfRenderer
{
    private const FRAME_LEFT = 42.0;
    private const FRAME_TOP = 42.0;
    private const FRAME_WIDTH = 511.0;
    private const FRAME_HEIGHT = 758.0;

    private const CONTENT_LEFT = 54.0;
    private const CONTENT_RIGHT = 541.0;

    private const FOOTER_LINE_TOP = 731.0;
    private const ITEMS_BOTTOM = 700.0;
    /** Reserves the totals block above the footer on the final page. */
    private const LAST_PAGE_ITEMS_BOTTOM = 600.0;

    private const LOGO_LEFT = 54.0;
    private const LOGO_TOP = 95.0;
    private const LOGO_WIDTH = 54.0;
    private const LOGO_HEIGHT = 36.0;

    private const FONT_BODY = 'dejavusans';
    private const FONT_DISPLAY = 'dejavuserif';

    private const GRAY_INK = 0;
    private const GRAY_MUTED = 64;
    private const GRAY_SECONDARY = 92;
    private const GRAY_RULE = 171;
    private const GRAY_HAIRLINE = 199;
    private const GRAY_FRAME = 140;
    private const GRAY_HEADER = 33;

    /**
     * @param array<string, string> $store Contact settings loaded by the
     *        controller; only store_email/store_phone are consumed.
     */
    public function render(Order $order, array $store = []): string
    {
        $this->configureCache();

        $pdf = new \TCPDF('P', 'pt', 'A4', true, 'UTF-8', false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetAutoPageBreak(false);
        $pdf->setCellPadding(0);
        $pdf->setImageScale(1);
        $pdf->SetCreator('Luce Bianca');
        $pdf->SetAuthor('Luce Bianca');
        $pdf->SetTitle('Luce Bianca delivery invoice LB-' . str_pad((string) $order->id, 6, '0', STR_PAD_LEFT));
        $pdf->SetSubject('Delivery invoice');
        $pdf->SetKeywords('Luce Bianca, invoice, order');

        $wrapper = new InvoiceTextWrapper(
            static fn (string $text, string $font, string $style, float $size): float =>
                $pdf->GetStringWidth($text, $font, $style, $size)
        );

        $contact = $this->storeContact($store);
        $customerBlock = $this->prepareCustomerBlock($order, $wrapper);
        $rows = $this->prepareRows($order, $wrapper);
        $pages = $this->packRows($rows, $customerBlock['height']);
        $pageCount = count($pages);

        foreach ($pages as $index => $page) {
            $pdf->AddPage();
            $this->drawFrame($pdf, $order);
            $tableTop = $index === 0
                ? $this->drawCustomerBlock($pdf, $customerBlock)
                : $this->drawContinuationHeading($pdf);

            $this->drawTableHeader($pdf, $tableTop);
            $rowTop = $tableTop + 42.0;
            foreach ($page['items'] as $row) {
                $this->drawRow($pdf, $row, $rowTop);
                $rowTop += $row['height'];
            }

            if ($page['last']) {
                $this->drawTotals($pdf, $order, $rowTop);
            }

            $this->drawFooter($pdf, $contact, $index + 1, $pageCount);
        }

        $output = $pdf->Output('', 'S');
        if (!is_string($output) || !str_starts_with($output, '%PDF-')) {
            throw new \RuntimeException('The invoice renderer did not produce a valid PDF document.');
        }

        return $output;
    }

    /**
     * Keeps TCPDF's scratch files inside the API storage directory when
     * possible. A read-only deployment falls back to the system temp dir
     * rather than failing an invoice download.
     */
    private function configureCache(): void
    {
        if (defined('K_PATH_CACHE')) {
            return;
        }

        $candidate = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage'
            . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'tcpdf';
        if (!is_dir($candidate)) {
            @mkdir($candidate, 0770, true);
        }

        $cache = is_dir($candidate) && is_writable($candidate)
            ? $candidate
            : sys_get_temp_dir();
        define('K_PATH_CACHE', rtrim($cache, '/\\') . '/');
    }

    /**
     * @param array<string, string> $store
     * @return list<string>
     */
    private function storeContact(array $store): array
    {
        $contact = [];
        foreach (['store_email', 'store_phone'] as $key) {
            $value = trim((string) ($store[$key] ?? ''));
            if ($value !== '') {
                $contact[] = $value;
            }
        }

        return $contact;
    }

    /**
     * @return array{
     *     left: list<array{text: string, style: string, size: float}>,
     *     right: list<array{text: string, style: string, size: float}>,
     *     height: float
     * }
     */
    private function prepareCustomerBlock(Order $order, InvoiceTextWrapper $wrapper): array
    {
        $name = $this->clean($order->customerName);
        if ($name === '') {
            $name = '-';
        }

        $nameLines = $wrapper->wrap($name, 238.0, self::FONT_BODY, 'B', 11.0);
        $left = [];
        foreach ($nameLines as $index => $line) {
            $left[] = [
                'text' => $line,
                'style' => $index === 0 ? 'B' : '',
                'size' => $index === 0 ? 11.0 : 9.0,
            ];
        }

        $phone = $this->clean($order->phone);
        if ($phone !== '') {
            foreach ($wrapper->wrap($phone, 242.0, self::FONT_BODY, '', 9.0) as $line) {
                $left[] = ['text' => $line, 'style' => '', 'size' => 9.0];
            }
        }

        $address = $this->clean(trim(
            $order->shippingAddress . ', ' . $order->city . ' ' . $order->postalCode
        ));
        if ($address === '') {
            $address = '-';
        }
        foreach ($wrapper->wrap($address, 242.0, self::FONT_BODY, '', 9.0) as $line) {
            $left[] = ['text' => $line, 'style' => '', 'size' => 9.0];
        }

        $method = match ($order->paymentMethod) {
            'whatsapp' => 'WhatsApp order',
            'cod' => 'Cash on delivery',
            default => 'Card payment',
        };
        $right = [[
            'text' => ucfirst($this->clean($order->status)),
            'style' => 'B',
            'size' => 10.0,
        ]];
        foreach ([
            'PAYMENT METHOD  ' . $method,
            'PAYMENT STATUS  ' . ucfirst($this->clean($order->paymentStatus)),
        ] as $line) {
            foreach ($wrapper->wrap($line, 200.0, self::FONT_BODY, '', 8.0) as $wrapped) {
                $right[] = ['text' => $wrapped, 'style' => '', 'size' => 8.0];
            }
        }

        $height = max(
            94.0,
            32.0 + max(count($left) * 14.0, count($right) * 16.0)
        );

        return ['left' => $left, 'right' => $right, 'height' => $height];
    }

    /**
     * @param array{
     *     left: list<array{text: string, style: string, size: float}>,
     *     right: list<array{text: string, style: string, size: float}>,
     *     height: float
     * } $block
     */
    private function drawCustomerBlock(\TCPDF $pdf, array $block): float
    {
        $top = 170.0;
        $this->textAt($pdf, 54.0, $top, 'DELIVERY TO', self::FONT_BODY, 'B', 8.0, self::GRAY_MUTED, 'L', 120.0);
        $this->textAt($pdf, 322.0, $top, 'ORDER STATUS', self::FONT_BODY, 'B', 8.0, self::GRAY_MUTED, 'L', 120.0);

        foreach ($block['left'] as $index => $line) {
            $this->textAt(
                $pdf,
                54.0,
                $top + 18.0 + ($index * 14.0),
                $line['text'],
                self::FONT_BODY,
                $line['style'],
                $line['size'],
                self::GRAY_INK,
                'L',
                250.0
            );
        }

        foreach ($block['right'] as $index => $line) {
            $this->textAt(
                $pdf,
                322.0,
                $top + 16.0 + ($index * 16.0),
                $line['text'],
                self::FONT_BODY,
                $line['style'],
                $line['size'],
                $index === 0 ? self::GRAY_INK : self::GRAY_SECONDARY,
                'L',
                210.0
            );
        }

        return $top + $block['height'];
    }

    private function drawContinuationHeading(\TCPDF $pdf): float
    {
        $this->textAt(
            $pdf,
            54.0,
            170.0,
            'ORDER ITEMS  /  CONTINUED',
            self::FONT_BODY,
            'B',
            10.0,
            self::GRAY_INK,
            'L',
            250.0
        );

        return 196.0;
    }

    private function drawFrame(\TCPDF $pdf, Order $order): void
    {
        $pdf->setDrawColor(self::GRAY_FRAME);
        $pdf->setLineWidth(0.35);
        $pdf->Rect(self::FRAME_LEFT, self::FRAME_TOP, self::FRAME_WIDTH, self::FRAME_HEIGHT, 'S');

        $pdf->setFillColor(self::GRAY_HEADER);
        $pdf->Rect(self::CONTENT_LEFT, 60.4, 487.0, 0.8, 'F');

        $logo = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR . 'invoice-logo.png';
        if (is_file($logo) && is_readable($logo)) {
            try {
                $pdf->Image(
                    $logo,
                    self::LOGO_LEFT,
                    self::LOGO_TOP,
                    self::LOGO_WIDTH,
                    self::LOGO_HEIGHT,
                    'PNG',
                    '',
                    '',
                    false, // the prepared asset must not be resized/recompressed when GD is installed
                    300,
                    '',
                    false,
                    false,
                    0,
                    false,
                    false,
                    false
                );
            } catch (\Throwable) {
                // Branding is decorative: a deployment that omitted the
                // prepared asset must not make the invoice unavailable.
            }
        }

        $this->textAt($pdf, 118.0, 99.0, 'Luce Bianca', self::FONT_DISPLAY, 'B', 19.0, self::GRAY_INK, 'L', 220.0);
        $this->textAt($pdf, 119.0, 114.0, 'CASUAL LUXURY  /  MOROCCO', self::FONT_BODY, '', 7.0, self::GRAY_SECONDARY, 'L', 220.0);

        $this->textAt($pdf, 320.0, 96.0, 'DELIVERY INVOICE', self::FONT_DISPLAY, 'B', 19.0, self::GRAY_INK, 'R', 200.0);
        $this->textAt(
            $pdf,
            270.0,
            113.0,
            'INVOICE  ' . $this->invoiceNumber($order),
            self::FONT_BODY,
            '',
            8.0,
            self::GRAY_SECONDARY,
            'R',
            250.0
        );
        $this->textAt(
            $pdf,
            250.0,
            127.0,
            'ORDER  #' . $order->id . '  /  ' . $this->invoiceDate($order->createdAt),
            self::FONT_BODY,
            '',
            8.0,
            self::GRAY_SECONDARY,
            'R',
            270.0
        );

        $pdf->setDrawColor(self::GRAY_RULE);
        $pdf->setLineWidth(0.35);
        $pdf->Line(self::CONTENT_LEFT, 146.0, self::CONTENT_RIGHT, 146.0);
    }

    private function drawTableHeader(\TCPDF $pdf, float $top): void
    {
        $pdf->setFillColor(self::GRAY_HEADER);
        $pdf->Rect(self::CONTENT_LEFT, $top, 487.0, 23.0, 'F');

        $baseline = $top + 16.0;
        $this->textAt($pdf, 54.0, $baseline, 'PRODUCT', self::FONT_BODY, 'B', 7.0, 255, 'L', 190.0);
        $this->textAt($pdf, 256.0, $baseline, 'VARIANT', self::FONT_BODY, 'B', 7.0, 255, 'L', 82.0);
        $this->textAt($pdf, 312.0, $baseline, 'QTY', self::FONT_BODY, 'B', 7.0, 255, 'R', 60.0);
        $this->textAt($pdf, 378.0, $baseline, 'UNIT PRICE', self::FONT_BODY, 'B', 7.0, 255, 'R', 70.0);
        $this->textAt($pdf, 454.0, $baseline, 'TOTAL', self::FONT_BODY, 'B', 7.0, 255, 'R', 79.0);
    }

    /**
     * @return list<array{
     *     name: list<string>,
     *     variant: list<string>,
     *     quantity: string,
     *     unit: string,
     *     line_total: string,
     *     height: float
     * }>
     */
    private function prepareRows(Order $order, InvoiceTextWrapper $wrapper): array
    {
        $rows = [];
        foreach ($order->items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $name = $this->clean((string) ($item['product_name'] ?? ''));
            if ($name === '') {
                $name = 'Product';
            }
            $nameLines = $wrapper->wrap($name, 190.0, self::FONT_BODY, 'B', 9.0);

            $parts = array_values(array_filter([
                $this->clean((string) ($item['size'] ?? '')),
                $this->clean((string) ($item['color'] ?? '')),
            ], static fn (string $value): bool => $value !== ''));
            $variant = $parts === [] ? '-' : implode(' / ', $parts);
            $variantLines = $wrapper->wrap($variant, 82.0, self::FONT_BODY, '', 8.0);

            $quantity = (string) max(0, (int) ($item['quantity'] ?? 0));
            $unit = (string) ($item['price_at_purchase'] ?? '0.00');
            $lineTotal = number_format((float) $unit * (int) $quantity, 2, '.', '');

            $height = max(
                30.0,
                (count($nameLines) * 12.0) + 12.0,
                (count($variantLines) * 11.0) + 8.0
            );

            $rows[] = [
                'name' => $nameLines,
                'variant' => $variantLines,
                'quantity' => $quantity,
                'unit' => $unit,
                'line_total' => $lineTotal,
                'height' => $height,
            ];
        }

        return $rows;
    }

    /**
     * Packs rows so the final page can always hold the totals block above the
     * footer. Non-final pages use the full item field; the final page is
     * simulated first at its reduced height.
     *
     * @param list<array{
     *     name: list<string>,
     *     variant: list<string>,
     *     quantity: string,
     *     unit: string,
     *     line_total: string,
     *     height: float
     * }> $rows
     * @return list<array{
     *     items: list<array{
     *         name: list<string>,
     *         variant: list<string>,
     *         quantity: string,
     *         unit: string,
     *         line_total: string,
     *         height: float
     *     }>,
     *     last: bool
     * }>
     */
    private function packRows(array $rows, float $customerBlockHeight): array
    {
        $count = count($rows);
        if ($count === 0) {
            return [['items' => [], 'last' => true]];
        }

        $firstRowTop = 170.0 + $customerBlockHeight + 42.0;
        $continuationRowTop = 196.0 + 42.0;
        $pages = [];
        $index = 0;
        $first = true;

        while ($index < $count) {
            $start = $first ? $firstRowTop : $continuationRowTop;

            // Can every remaining row fit on this page while leaving the
            // totals block above the footer? Then this is the final page.
            $simulated = $start;
            $probe = $index;
            while ($probe < $count && $simulated + $rows[$probe]['height'] <= self::LAST_PAGE_ITEMS_BOTTOM) {
                $simulated += $rows[$probe]['height'];
                $probe++;
            }
            if ($probe === $count) {
                $pages[] = ['items' => array_slice($rows, $index), 'last' => true];
                break;
            }

            // Otherwise fill the page using the full field. At least one row
            // per page guarantees forward progress even for an extreme value.
            $items = [];
            $used = $start;
            while ($index < $count && $used + $rows[$index]['height'] <= self::ITEMS_BOTTOM) {
                $items[] = $rows[$index];
                $used += $rows[$index]['height'];
                $index++;
            }
            if ($items === [] && $index < $count) {
                $items[] = $rows[$index];
                $index++;
            }
            $pages[] = ['items' => $items, 'last' => false];
            $first = false;
        }

        // An exceptionally tall row can consume the reserved total space on
        // every page. Give the totals a clean final page rather than drawing
        // them over the footer.
        if ($pages === [] || $pages[count($pages) - 1]['last'] !== true) {
            $pages[] = ['items' => [], 'last' => true];
        }

        return $pages;
    }

    /**
     * @param array{
     *     name: list<string>,
     *     variant: list<string>,
     *     quantity: string,
     *     unit: string,
     *     line_total: string,
     *     height: float
     * } $row
     */
    private function drawRow(\TCPDF $pdf, array $row, float $top): void
    {
        foreach ($row['name'] as $index => $line) {
            $this->textAt(
                $pdf,
                54.0,
                $top + ($index * 12.0),
                $line,
                self::FONT_BODY,
                $index === 0 ? 'B' : '',
                $index === 0 ? 9.0 : 8.0,
                self::GRAY_INK,
                'L',
                190.0
            );
        }

        foreach ($row['variant'] as $index => $line) {
            $this->textAt(
                $pdf,
                256.0,
                $top + ($index * 11.0),
                $line,
                self::FONT_BODY,
                '',
                8.0,
                self::GRAY_MUTED,
                'L',
                82.0
            );
        }

        $this->textAt($pdf, 312.0, $top, $row['quantity'], self::FONT_BODY, '', 9.0, self::GRAY_HEADER, 'R', 60.0);
        $this->textAt(
            $pdf,
            378.0,
            $top,
            number_format((float) $row['unit'], 2, '.', ',') . ' MAD',
            self::FONT_BODY,
            '',
            8.0,
            self::GRAY_HEADER,
            'R',
            70.0
        );
        $this->textAt(
            $pdf,
            454.0,
            $top,
            number_format((float) $row['line_total'], 2, '.', ',') . ' MAD',
            self::FONT_BODY,
            'B',
            8.0,
            self::GRAY_HEADER,
            'R',
            79.0
        );

        $pdf->setDrawColor(self::GRAY_HAIRLINE);
        $pdf->setLineWidth(0.3);
        $pdf->Line(
            self::CONTENT_LEFT,
            $top + $row['height'] - 7.0,
            self::CONTENT_RIGHT,
            $top + $row['height'] - 7.0
        );
    }

    private function drawTotals(\TCPDF $pdf, Order $order, float $nextRowTop): void
    {
        $money = static fn (string $amount): string =>
            number_format((float) $amount, 2, '.', ',') . ' MAD';

        $pdf->setDrawColor(self::GRAY_HEADER);
        $pdf->setLineWidth(0.6);
        $pdf->Line(331.0, $nextRowTop + 14.0, self::CONTENT_RIGHT, $nextRowTop + 14.0);

        foreach ([
            ['Subtotal', $order->subtotalAmount],
            ['Discount', $order->discountAmount],
            ['Shipping', $order->shippingCost],
        ] as $index => [$label, $amount]) {
            $top = $nextRowTop + 36.0 + ($index * 18.0);
            $this->textAt($pdf, 351.0, $top, $label, self::FONT_BODY, '', 8.0, self::GRAY_MUTED, 'L', 100.0);
            $this->textAt(
                $pdf,
                351.0,
                $top,
                $money((string) $amount),
                self::FONT_BODY,
                '',
                8.0,
                self::GRAY_HEADER,
                'R',
                182.0
            );
        }

        $pdf->setDrawColor(self::GRAY_HEADER);
        $pdf->setLineWidth(0.6);
        $pdf->Line(351.0, $nextRowTop + 85.0, self::CONTENT_RIGHT, $nextRowTop + 85.0);

        $label = 'GRAND TOTAL';
        $amount = $money($order->totalAmount);
        $this->textAt(
            $pdf,
            351.0,
            $nextRowTop + 102.0,
            $label,
            self::FONT_BODY,
            'B',
            9.0,
            self::GRAY_INK,
            'L',
            120.0
        );
        $this->textAt(
            $pdf,
            351.0,
            $nextRowTop + 103.0,
            $amount,
            self::FONT_DISPLAY,
            'B',
            $this->grandTotalSize($pdf, $label, $amount),
            self::GRAY_INK,
            'R',
            182.0
        );
    }

    /**
     * Picks the largest display size that keeps the grand-total amount clear
     * of its label. Before this, a large order total printed underneath the
     * label because the amount used a fixed 14pt size.
     */
    private function grandTotalSize(\TCPDF $pdf, string $label, string $amount): float
    {
        $labelWidth = (float) $pdf->GetStringWidth($label, self::FONT_BODY, 'B', 9.0);
        foreach ([14.0, 12.0, 11.0, 10.0, 9.0, 8.0] as $size) {
            $amountWidth = (float) $pdf->GetStringWidth($amount, self::FONT_DISPLAY, 'B', $size);
            if ($labelWidth + 12.0 + $amountWidth <= 182.0) {
                return $size;
            }
        }

        return 8.0;
    }

    /**
     * @param list<string> $contact
     */
    private function drawFooter(\TCPDF $pdf, array $contact, int $page, int $pageCount): void
    {
        $pdf->setDrawColor(self::GRAY_RULE);
        $pdf->setLineWidth(0.35);
        $pdf->Line(self::CONTENT_LEFT, self::FOOTER_LINE_TOP, self::CONTENT_RIGHT, self::FOOTER_LINE_TOP);

        $this->textAt(
            $pdf,
            54.0,
            751.0,
            'Thank you for shopping with Luce Bianca.',
            self::FONT_BODY,
            'B',
            9.0,
            self::GRAY_INK,
            'L',
            320.0
        );
        $this->textAt(
            $pdf,
            54.0,
            766.0,
            'This delivery invoice is generated from your confirmed order details.',
            self::FONT_BODY,
            '',
            7.0,
            self::GRAY_SECONDARY,
            'L',
            380.0
        );
        if ($contact !== []) {
            $this->textAt(
                $pdf,
                54.0,
                781.0,
                implode('  /  ', $contact),
                self::FONT_BODY,
                '',
                7.0,
                self::GRAY_SECONDARY,
                'L',
                380.0
            );
        }
        $this->textAt(
            $pdf,
            441.0,
            781.0,
            'PAGE ' . $page . ' / ' . $pageCount,
            self::FONT_BODY,
            '',
            7.0,
            self::GRAY_SECONDARY,
            'R',
            100.0
        );
    }

    /**
     * Draws a single line at a top coordinate. TCPDF's Cell keeps text on one
     * measurable line; wrapping remains the caller's responsibility.
     */
    private function textAt(
        \TCPDF $pdf,
        float $x,
        float $top,
        string $text,
        string $font,
        string $style,
        float $size,
        int $gray = 0,
        string $align = 'L',
        float $width = 0.0
    ): void {
        if ($text === '') {
            return;
        }

        $ascent = $pdf->getFontAscent($font, $style, $size);
        $pdf->setFont($font, $style, $size);
        $pdf->setTextColor($gray);
        $pdf->SetXY($x, $top - $ascent);
        $pdf->Cell(
            $width > 0.0 ? $width : self::CONTENT_RIGHT - $x,
            max(10.0, $size * 1.35),
            $text,
            0,
            0,
            $align,
            false,
            '',
            0,
            true,
            'T',
            'T'
        );
    }

    private function invoiceNumber(Order $order): string
    {
        return 'LB-' . str_pad((string) $order->id, 6, '0', STR_PAD_LEFT);
    }

    private function invoiceDate(string $stored): string
    {
        try {
            return (new \DateTimeImmutable($stored))->format('d M Y, H:i');
        } catch (\Throwable) {
            return $stored;
        }
    }

    /**
     * Removes NUL/control bytes before the PDF encoder sees them. The wrapper
     * owns whitespace normalisation; this only guards invalid database values.
     */
    private function clean(string $value): string
    {
        return trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value));
    }
}
