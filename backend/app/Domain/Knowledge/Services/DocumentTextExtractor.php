<?php

namespace App\Domain\Knowledge\Services;

use Smalot\PdfParser\Parser;
use Throwable;

class DocumentTextExtractor
{
    /**
     * Extract clean readable text from an uploaded file or file path.
     *
     * @return array{text: ?string, pages_count: int, error: ?string}
     */
    public function extractText(string $filePath, ?string $extension = null): array
    {
        if (!file_exists($filePath) || !is_readable($filePath)) {
            return [
                'text' => null,
                'pages_count' => 0,
                'error' => 'FILE_NOT_FOUND',
            ];
        }

        $ext = strtolower($extension ?: pathinfo($filePath, PATHINFO_EXTENSION));

        if (in_array($ext, ['txt', 'md', 'json', 'csv'], true)) {
            $content = file_get_contents($filePath);
            $clean = trim((string) $content);
            if (mb_strlen($clean) < 10) {
                return ['text' => null, 'pages_count' => 1, 'error' => 'EMPTY_CONTENT'];
            }
            return ['text' => $clean, 'pages_count' => 1, 'error' => null];
        }

        if ($ext === 'pdf') {
            return $this->extractPdfText($filePath);
        }

        // Generic fallback for plain text formats
        $content = @file_get_contents($filePath);
        $clean = trim((string) $content);
        if (mb_strlen($clean) < 20 || !mb_check_encoding($clean, 'UTF-8')) {
            return ['text' => null, 'pages_count' => 0, 'error' => 'UNSUPPORTED_OR_BINARY_FORMAT'];
        }

        return ['text' => $clean, 'pages_count' => 1, 'error' => null];
    }

    /**
     * Robust PDF text extraction supporting multi-page, compressed FlateDecode,
     * embedded font mappings, unicode characters, and scanned/empty detection.
     *
     * @return array{text: ?string, pages_count: int, error: ?string}
     */
    private function extractPdfText(string $filePath): array
    {
        $raw = @file_get_contents($filePath);
        if (!$raw || strpos($raw, '%PDF-') === false) {
            return ['text' => null, 'pages_count' => 0, 'error' => 'INVALID_PDF_HEADER'];
        }

        try {
            $parser = new Parser();
            $pdf = $parser->parseFile($filePath);
            $pages = $pdf->getPages();
            $pageCount = count($pages);

            $text = $pdf->getText();
            $cleaned = preg_replace('/[^\P{C}\n\t]+/u', '', (string) $text);
            $cleaned = preg_replace('/[ \t]+/', ' ', (string) $cleaned);
            $cleaned = trim((string) preg_replace('/\n{3,}/', "\n\n", (string) $cleaned));

            $alphaCount = preg_match_all('/[\p{L}\p{N}]/u', $cleaned);
            if ($alphaCount < 20) {
                return [
                    'text' => null,
                    'pages_count' => max(1, $pageCount),
                    'error' => 'EMPTY_OR_SCANNED_PDF',
                ];
            }

            return [
                'text' => $cleaned,
                'pages_count' => max(1, $pageCount),
                'error' => null,
            ];
        } catch (Throwable $e) {
            // Secondary stream parser for raw text streams
            if (preg_match_all('/BT\s*(.*?)\s*ET/s', $raw, $matches)) {
                $extracted = '';
                foreach ($matches[1] as $block) {
                    if (preg_match_all('/\((.*?)\)\s*Tj/s', $block, $tjMatches)) {
                        $extracted .= implode(' ', $tjMatches[1]) . "\n";
                    }
                }
                $cleanStream = trim(preg_replace('/[ \t]+/', ' ', $extracted));
                if (mb_strlen($cleanStream) >= 20) {
                    return [
                        'text' => $cleanStream,
                        'pages_count' => 1,
                        'error' => null,
                    ];
                }
            }

            if (str_contains($raw, '%PDF')) {
                return [
                    'text' => null,
                    'pages_count' => 0,
                    'error' => 'EMPTY_OR_SCANNED_PDF',
                ];
            }

            return [
                'text' => null,
                'pages_count' => 0,
                'error' => 'PDF_PARSING_FAILED',
            ];
        }
    }
}

