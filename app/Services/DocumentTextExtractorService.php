<?php

namespace App\Services;

use Barryvdh\DomPDF\Facade\Pdf;
use DOMDocument;
use Exception;
use InvalidArgumentException;
use ZipArchive;

class DocumentTextExtractorService
{
    public const ALLOWED_EXTENSIONS = ['docx', 'pdf', 'pptx', 'xlsx', 'txt'];

    public const MAX_FILE_SIZE_BYTES = 5242880; // 5 MB (5120 KB)

    protected const MAX_ZIP_ENTRIES = 500;

    protected const MAX_XML_ENTRY_BYTES = 10485760; // 10 MB

    protected const MAX_TOTAL_EXTRACTED_BYTES = 20971520; // 20 MB

    /**
     * Extract paragraphs from a supported document file.
     *
     * @return array<int, string>
     * @throws Exception
     */
    public function extractParagraphs(string $filePath, string $extension): array
    {
        $ext = strtolower(trim($extension));
        if (!in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
            throw new InvalidArgumentException('Format file tidak didukung. Gunakan DOCX, PDF, PPTX, XLSX, atau TXT.');
        }

        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new Exception('File dokumen tidak dapat dibaca.');
        }

        $size = filesize($filePath);
        if ($size === false || $size <= 0) {
            throw new InvalidArgumentException('File dokumen kosong.');
        }

        if ($size > self::MAX_FILE_SIZE_BYTES) {
            throw new InvalidArgumentException('Ukuran file melebihi batas maksimal 5 MB.');
        }

        $paragraphs = match ($ext) {
            'docx' => $this->extractDocxParagraphs($filePath),
            'pptx' => $this->extractPptxParagraphs($filePath),
            'xlsx' => $this->extractXlsxParagraphs($filePath),
            'txt' => $this->extractTxtParagraphs($filePath),
            'pdf' => $this->extractPdfParagraphs($filePath),
        };

        $paragraphs = array_values(array_filter(array_map('trim', $paragraphs), fn (string $p) => $p !== ''));

        if (empty($paragraphs)) {
            throw new Exception('Tidak ada teks yang dapat diekstrak dari dokumen.');
        }

        return $paragraphs;
    }

    /**
     * Extract full normalized text from a supported document file.
     *
     * @throws Exception
     */
    public function extractText(string $filePath, string $extension): string
    {
        return implode("\n\n", $this->extractParagraphs($filePath, $extension));
    }

    /**
     * Load XML safely while blocking XXE/DTD attacks and network entity resolution.
     *
     * @throws Exception
     */
    public function loadXmlSecurely(string $xml): DOMDocument
    {
        if (trim($xml) === '') {
            throw new Exception('Konten XML dokumen kosong.');
        }

        if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $xml)) {
            throw new Exception('Dokumen mengandung deklarasi XML yang tidak diizinkan.');
        }

        $previousState = libxml_use_internal_errors(true);

        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
            libxml_clear_errors();

            if (!$loaded) {
                throw new Exception('Struktur XML dokumen tidak valid.');
            }

            return $dom;
        } finally {
            libxml_use_internal_errors($previousState);
        }
    }

    /**
     * Build downloadable export file payload ('txt', 'docx', or 'pdf').
     *
     * @return array{content: string, mime: string, filename: string}
     * @throws Exception
     */
    public function buildExportFile(string $text, string $format, string $baseFilename = 'harakat-document'): array
    {
        $format = strtolower(trim($format));
        if (!in_array($format, ['txt', 'docx', 'pdf'], true)) {
            throw new InvalidArgumentException('Format ekspor tidak valid. Gunakan txt, docx, atau pdf.');
        }

        $safeBase = $this->sanitizeFilename($baseFilename);
        $normalizedText = str_replace(["\r\n", "\r"], "\n", $text);

        return match ($format) {
            'txt' => [
                'content' => $normalizedText,
                'mime' => 'text/plain; charset=utf-8',
                'filename' => $safeBase . '.txt',
            ],
            'docx' => [
                'content' => $this->buildDocxBytes($normalizedText),
                'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'filename' => $safeBase . '.docx',
            ],
            'pdf' => [
                'content' => $this->buildPdfBytes($normalizedText),
                'mime' => 'application/pdf',
                'filename' => $safeBase . '.pdf',
            ],
        };
    }

    /**
     * Sanitize export filename strictly to prevent header injection or path traversal.
     */
    public function sanitizeFilename(string $filename): string
    {
        $base = pathinfo($filename, PATHINFO_FILENAME);
        $sanitized = preg_replace('/[^A-Za-z0-9_-]+/', '-', $base) ?? '';
        $sanitized = trim($sanitized, '-_');
        if ($sanitized === '') {
            return 'harakat-document';
        }

        return substr($sanitized, 0, 80);
    }

    /**
     * Open OOXML zip archive with magic-header and entry-count zip-bomb protection.
     *
     * @throws Exception
     */
    protected function openZipArchive(string $filePath): ZipArchive
    {
        $magic = @file_get_contents($filePath, false, null, 0, 4);
        if (!is_string($magic) || !in_array($magic, ["PK\x03\x04", "PK\x05\x06", "PK\x07\x08"], true)) {
            throw new InvalidArgumentException('File arsip dokumen tidak valid atau format tidak sesuai.');
        }

        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new Exception('File arsip dokumen rusak atau tidak valid.');
        }

        if ($zip->numFiles > self::MAX_ZIP_ENTRIES) {
            $zip->close();
            throw new Exception('Dokumen melebihi batas jumlah entri arsip yang diizinkan.');
        }

        return $zip;
    }

    /**
     * Read a single entry from ZipArchive into memory with strict size caps.
     *
     * @throws Exception
     */
    protected function readZipEntry(ZipArchive $zip, string $entryName, int &$totalBytes, int $flags = 0): ?string
    {
        $index = $zip->locateName($entryName, $flags);
        if ($index === false) {
            return null;
        }

        $stat = $zip->statIndex($index);
        if ($stat !== false && ($stat['size'] ?? 0) > self::MAX_XML_ENTRY_BYTES) {
            throw new Exception('Entri dokumen melebihi batas ukuran yang diizinkan.');
        }

        // Bound libzip decompression to MAX_XML_ENTRY_BYTES + 1 to defend against spoofed ZIP headers
        $content = $zip->getFromIndex($index, self::MAX_XML_ENTRY_BYTES + 1);
        if ($content === false) {
            return null;
        }

        $length = strlen($content);
        if ($length > self::MAX_XML_ENTRY_BYTES) {
            throw new Exception('Entri dokumen melebihi batas ukuran yang diizinkan.');
        }

        $totalBytes += $length;
        if ($totalBytes > self::MAX_TOTAL_EXTRACTED_BYTES) {
            throw new Exception('Total ukuran ekstrak dokumen melebihi batas yang diizinkan.');
        }

        return $content;
    }

    /**
     * Extract paragraphs from .docx (word/document.xml).
     *
     * @return array<int, string>
     * @throws Exception
     */
    protected function extractDocxParagraphs(string $filePath): array
    {
        $zip = $this->openZipArchive($filePath);
        $totalBytes = 0;

        try {
            $xml = $this->readZipEntry($zip, 'word/document.xml', $totalBytes);
            if ($xml === null) {
                throw new Exception('File DOCX tidak memiliki word/document.xml yang valid.');
            }
        } finally {
            $zip->close();
        }

        $dom = $this->loadXmlSecurely($xml);
        $paragraphs = [];

        foreach ($dom->getElementsByTagName('*') as $node) {
            if ($node->localName !== 'p') {
                continue;
            }

            $buffer = '';
            foreach ($node->getElementsByTagName('*') as $child) {
                if ($child->localName === 't') {
                    $buffer .= $child->textContent;
                } elseif ($child->localName === 'tab') {
                    $buffer .= ' ';
                } elseif ($child->localName === 'br') {
                    $buffer .= "\n";
                }
            }

            $trimmed = trim($buffer);
            if ($trimmed !== '') {
                $paragraphs[] = $trimmed;
            }
        }

        return $paragraphs;
    }

    /**
     * Extract paragraphs from .pptx slides sorted numerically.
     *
     * @return array<int, string>
     * @throws Exception
     */
    protected function extractPptxParagraphs(string $filePath): array
    {
        $zip = $this->openZipArchive($filePath);
        $totalBytes = 0;
        $slideEntries = [];

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if ($name !== false && preg_match('#^ppt/slides/slide(\d+)\.xml$#i', $name, $matches)) {
                    $slideEntries[(int) $matches[1]] = $name;
                }
            }

            if (empty($slideEntries)) {
                throw new Exception('Tidak ditemukan slide pada file PPTX.');
            }

            ksort($slideEntries, SORT_NUMERIC);
            $paragraphs = [];

            foreach ($slideEntries as $entryName) {
                $xml = $this->readZipEntry($zip, $entryName, $totalBytes);
                if ($xml === null) {
                    continue;
                }

                $dom = $this->loadXmlSecurely($xml);
                $foundParagraphNodes = false;

                foreach ($dom->getElementsByTagName('*') as $node) {
                    if ($node->localName !== 'p') {
                        continue;
                    }
                    $foundParagraphNodes = true;
                    $buffer = '';
                    foreach ($node->getElementsByTagName('*') as $child) {
                        if ($child->localName === 't') {
                            $buffer .= $child->textContent;
                        }
                    }
                    $trimmed = trim($buffer);
                    if ($trimmed !== '') {
                        $paragraphs[] = $trimmed;
                    }
                }

                if (!$foundParagraphNodes) {
                    $buffer = '';
                    foreach ($dom->getElementsByTagName('*') as $node) {
                        if ($node->localName === 't') {
                            $buffer .= ($buffer === '' ? '' : ' ') . trim($node->textContent);
                        }
                    }
                    if (trim($buffer) !== '') {
                        $paragraphs[] = trim($buffer);
                    }
                }
            }

            return $paragraphs;
        } finally {
            $zip->close();
        }
    }

    /**
     * Extract rows/cells from .xlsx (xl/sharedStrings.xml + xl/worksheets/sheet*.xml).
     *
     * @return array<int, string>
     * @throws Exception
     */
    protected function extractXlsxParagraphs(string $filePath): array
    {
        $zip = $this->openZipArchive($filePath);
        $totalBytes = 0;

        try {
            $sharedStrings = [];
            $sharedXml = $this->readZipEntry($zip, 'xl/sharedStrings.xml', $totalBytes, ZipArchive::FL_NOCASE);
            if ($sharedXml !== null) {
                $sharedDom = $this->loadXmlSecurely($sharedXml);
                foreach ($sharedDom->getElementsByTagName('*') as $node) {
                    if ($node->localName !== 'si') {
                        continue;
                    }
                    $str = '';
                    foreach ($node->getElementsByTagName('*') as $child) {
                        if ($child->localName === 't') {
                            $str .= $child->textContent;
                        }
                    }
                    $sharedStrings[] = $str;
                }
            }

            $sheetEntries = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if ($name !== false && preg_match('#^xl/worksheets/sheet(\d+)\.xml$#i', $name, $matches)) {
                    $sheetEntries[(int) $matches[1]] = $name;
                }
            }

            if (empty($sheetEntries)) {
                throw new Exception('Tidak ditemukan worksheet pada file XLSX.');
            }

            ksort($sheetEntries, SORT_NUMERIC);
            $paragraphs = [];

            foreach ($sheetEntries as $entryName) {
                $xml = $this->readZipEntry($zip, $entryName, $totalBytes);
                if ($xml === null) {
                    continue;
                }

                $dom = $this->loadXmlSecurely($xml);
                foreach ($dom->getElementsByTagName('*') as $rowNode) {
                    if ($rowNode->localName !== 'row') {
                        continue;
                    }

                    $cells = [];
                    foreach ($rowNode->childNodes as $cellNode) {
                        if (!($cellNode instanceof \DOMElement) || $cellNode->localName !== 'c') {
                            continue;
                        }

                        $type = $cellNode->getAttribute('t');
                        $value = '';

                        if ($type === 'inlineStr') {
                            foreach ($cellNode->getElementsByTagName('*') as $child) {
                                if ($child->localName === 't') {
                                    $value .= $child->textContent;
                                }
                            }
                        } else {
                            foreach ($cellNode->childNodes as $child) {
                                if ($child instanceof \DOMElement && $child->localName === 'v') {
                                    $rawVal = trim($child->textContent);
                                    if ($type === 's') {
                                        $value = ($rawVal !== '' && is_numeric($rawVal))
                                            ? ($sharedStrings[(int) $rawVal] ?? '')
                                            : '';
                                    } else {
                                        $value = $rawVal;
                                    }
                                    break;
                                }
                            }
                        }

                        $value = trim($value);
                        if ($value !== '') {
                            $cells[] = $value;
                        }
                    }

                    if (!empty($cells)) {
                        $paragraphs[] = implode(' ', $cells);
                    }
                }
            }

            return $paragraphs;
        } finally {
            $zip->close();
        }
    }

    /**
     * Extract paragraphs from .txt with UTF-8 normalization.
     *
     * @return array<int, string>
     * @throws Exception
     */
    protected function extractTxtParagraphs(string $filePath): array
    {
        $raw = file_get_contents($filePath);
        if ($raw === false) {
            throw new Exception('Gagal membaca file TXT.');
        }

        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $raw) || preg_match('/^\s*<\?(?:php|=)/i', $raw)) {
            throw new InvalidArgumentException('File TXT mengandung data biner atau skrip yang tidak valid.');
        }

        // Strip UTF-8 BOM
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }

        if (!mb_check_encoding($raw, 'UTF-8')) {
            $converted = @mb_convert_encoding($raw, 'UTF-8', 'Windows-1256,ISO-8859-1');
            $raw = is_string($converted) ? $converted : (@iconv('UTF-8', 'UTF-8//IGNORE', $raw) ?: '');
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", $raw);

        return preg_split('/\n+/', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Extract text paragraphs from .pdf (both FlateDecode compressed and uncompressed streams).
     *
     * @return array<int, string>
     * @throws Exception
     */
    protected function extractPdfParagraphs(string $filePath): array
    {
        $raw = file_get_contents($filePath);
        $headerSlice = $raw !== false ? substr($raw, 0, 64) : '';
        if ($raw === false || !preg_match('/^(?:\xEF\xBB\xBF)?[\x20\t\r\n]*%PDF-/s', $headerSlice)) {
            throw new InvalidArgumentException('File PDF tidak valid.');
        }

        $contentStreams = [];
        $foundAnyStream = false;
        $totalDecompressedBytes = 0;
        $offset = 0;
        $rawLength = strlen($raw);

        while (($streamPos = strpos($raw, 'stream', $offset)) !== false) {
            // Do not match 'stream' inside identifiers such as 'endstream'
            if ($streamPos > 0 && (ctype_alnum($raw[$streamPos - 1]) || $raw[$streamPos - 1] === '_')) {
                $offset = $streamPos + 6;
                continue;
            }

            // Ensure 'stream' is followed by CR/LF (PDF spec)
            $afterStream = $streamPos + 6;
            if ($afterStream >= $rawLength) {
                break;
            }

            if (substr($raw, $afterStream, 2) === "\r\n") {
                $dataStart = $afterStream + 2;
            } elseif ($raw[$afterStream] === "\n" || $raw[$afterStream] === "\r") {
                $dataStart = $afterStream + 1;
            } else {
                $offset = $afterStream;
                continue;
            }

            $endStreamPos = strpos($raw, 'endstream', $dataStart);
            if ($endStreamPos === false) {
                break;
            }

            $foundAnyStream = true;
            $winStart = max($offset, $streamPos - 1024);
            $dictWindow = substr($raw, $winStart, $streamPos - $winStart);
            $lastEndObj = strrpos($dictWindow, 'endobj');
            if ($lastEndObj !== false) {
                $dictWindow = substr($dictWindow, $lastEndObj + 6);
            }

            // Skip binary image and embedded font streams so arbitrary bytes aren't parsed as BT...ET
            if (preg_match('/\/Subtype\s*\/Image\b|\/FontFile[23]?\b|\/CIDToGIDMap\b|\/Length1\b/i', $dictWindow)) {
                $offset = $endStreamPos + 9;
                continue;
            }

            $streamData = substr($raw, $dataStart, $endStreamPos - $dataStart);
            // Trim single trailing EOL immediately before endstream
            $trimmedStreamData = rtrim($streamData, "\r\n");

            if (preg_match('/\/FlateDecode\b|\/Fl\b/', $dictWindow)) {
                $remainingBudget = self::MAX_TOTAL_EXTRACTED_BYTES - $totalDecompressedBytes;
                if ($remainingBudget <= 0) {
                    throw new Exception('Ukuran konten PDF terkompresi melebihi batas yang diizinkan.');
                }

                $streamCap = min(self::MAX_XML_ENTRY_BYTES, $remainingBudget);
                $decompressed = $this->decompressPdfFlateStream($streamData, $trimmedStreamData, $streamCap);

                if ($decompressed !== null) {
                    $totalDecompressedBytes += strlen($decompressed);
                    if ($totalDecompressedBytes > self::MAX_TOTAL_EXTRACTED_BYTES) {
                        throw new Exception('Ukuran konten PDF terkompresi melebihi batas yang diizinkan.');
                    }
                    $contentStreams[] = $decompressed;
                }
            } else {
                $contentStreams[] = $streamData;
            }

            $offset = $endStreamPos + 9;
        }

        // Only scan raw PDF outside streams if the PDF contained no stream objects at all
        if (!$foundAnyStream) {
            $contentStreams[] = $raw;
        }

        $extractedLines = [];
        foreach ($contentStreams as $streamText) {
            if (!str_contains($streamText, 'BT')) {
                continue;
            }
            $lines = $this->parsePdfTextObjects($streamText);
            foreach ($lines as $line) {
                $trimmed = trim($line);
                if ($trimmed !== '') {
                    $extractedLines[] = $trimmed;
                }
            }
        }

        if (empty($extractedLines)) {
            throw new Exception('PDF tidak mengandung teks yang dapat diekstrak. Kemungkinan dokumen berupa hasil scan atau gambar.');
        }

        return $extractedLines;
    }

    /**
     * Parse BT...ET text blocks in a PDF content stream.
     *
     * @return array<int, string>
     */
    protected function parsePdfTextObjects(string $stream): array
    {
        $lines = [];
        if (!preg_match_all('/(?<![A-Za-z0-9_])BT\b(.*?)\bET(?![A-Za-z0-9_])/s', $stream, $blocks)) {
            return $lines;
        }

        foreach ($blocks[1] as $block) {
            $currentLine = '';
            $len = strlen($block);
            $i = 0;

            while ($i < $len) {
                $ch = $block[$i];

                // Skip whitespace
                if (ctype_space($ch)) {
                    $i++;
                    continue;
                }

                // Skip PDF comments
                if ($ch === '%') {
                    $nl = strpos($block, "\n", $i);
                    $i = $nl === false ? $len : $nl + 1;
                    continue;
                }

                // Literal string (...)
                if ($ch === '(') {
                    [$decoded, $nextPos] = $this->readPdfLiteralString($block, $i);
                    $i = $nextPos;
                    $currentLine .= $decoded;
                    continue;
                }

                // Hex string <...> (ignore <<...>> dictionaries)
                if ($ch === '<') {
                    if ($i + 1 < $len && $block[$i + 1] === '<') {
                        $i += 2;
                        continue;
                    }
                    $endHex = strpos($block, '>', $i + 1);
                    if ($endHex === false) {
                        break;
                    }
                    $hex = substr($block, $i + 1, $endHex - $i - 1);
                    $currentLine .= $this->decodePdfHexString($hex);
                    $i = $endHex + 1;
                    continue;
                }

                // TJ array [...]
                if ($ch === '[') {
                    [$arrayText, $nextPos] = $this->readPdfTextArray($block, $i);
                    $currentLine .= $arrayText;
                    $i = $nextPos;
                    continue;
                }

                // Read operator/number token
                $start = $i;
                while ($i < $len && !ctype_space($block[$i]) && !in_array($block[$i], ['(', '<', '[', ']', '>', ')'], true)) {
                    $i++;
                }
                if ($i === $start) {
                    $i++;
                    continue;
                }
                $token = substr($block, $start, $i - $start);

                if (in_array($token, ['Td', 'TD', 'T*', "'", '"'], true)) {
                    if (trim($currentLine) !== '') {
                        $lines[] = trim($currentLine);
                        $currentLine = '';
                    }
                }
            }

            if (trim($currentLine) !== '') {
                $lines[] = trim($currentLine);
            }
        }

        return $lines;
    }

    /**
     * Read a PDF literal string starting at '(' with nested parentheses and escape sequences.
     *
     * @return array{0: string, 1: int}
     */
    protected function readPdfLiteralString(string $block, int $startPos): array
    {
        $len = strlen($block);
        $i = $startPos + 1;
        $depth = 1;
        $bytes = '';

        while ($i < $len && $depth > 0) {
            $ch = $block[$i];

            if ($ch === '\\') {
                $i++;
                if ($i >= $len) {
                    break;
                }
                $esc = $block[$i];
                switch ($esc) {
                    case 'n':
                        $bytes .= "\n";
                        $i++;
                        break;
                    case 'r':
                        $bytes .= "\r";
                        $i++;
                        break;
                    case 't':
                        $bytes .= "\t";
                        $i++;
                        break;
                    case 'b':
                        $bytes .= "\b";
                        $i++;
                        break;
                    case 'f':
                        $bytes .= "\f";
                        $i++;
                        break;
                    case "\r":
                        $i++;
                        if ($i < $len && $block[$i] === "\n") {
                            $i++;
                        }
                        break;
                    case "\n":
                        $i++;
                        break;
                    default:
                        if ($esc >= '0' && $esc <= '7') {
                            $octal = $esc;
                            for ($k = 0; $k < 2 && ($i + 1) < $len; $k++) {
                                $next = $block[$i + 1];
                                if ($next >= '0' && $next <= '7') {
                                    $octal .= $next;
                                    $i++;
                                } else {
                                    break;
                                }
                            }
                            $bytes .= chr(octdec($octal));
                            $i++;
                        } else {
                            $bytes .= $esc;
                            $i++;
                        }
                        break;
                }
                continue;
            }

            if ($ch === '(') {
                $depth++;
                $bytes .= $ch;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth > 0) {
                    $bytes .= $ch;
                }
            } else {
                $bytes .= $ch;
            }
            $i++;
        }

        return [$this->decodePdfByteString($bytes), $i];
    }

    /**
     * Read a PDF TJ array `[...]`.
     *
     * @return array{0: string, 1: int}
     */
    protected function readPdfTextArray(string $block, int $startPos): array
    {
        $len = strlen($block);
        $i = $startPos + 1;
        $out = '';

        while ($i < $len) {
            $ch = $block[$i];
            if ($ch === ']') {
                $i++;
                break;
            }
            if (ctype_space($ch)) {
                $i++;
                continue;
            }
            if ($ch === '(') {
                [$decoded, $nextPos] = $this->readPdfLiteralString($block, $i);
                $out .= $decoded;
                $i = $nextPos;
                continue;
            }
            if ($ch === '<') {
                $endHex = strpos($block, '>', $i + 1);
                if ($endHex === false) {
                    $i = $len;
                    break;
                }
                $hex = substr($block, $i + 1, $endHex - $i - 1);
                $out .= $this->decodePdfHexString($hex);
                $i = $endHex + 1;
                continue;
            }

            $numStart = $i;
            while ($i < $len && !ctype_space($block[$i]) && !in_array($block[$i], ['(', '<', ']'], true)) {
                $i++;
            }
            $numToken = substr($block, $numStart, $i - $numStart);
            if (is_numeric($numToken) && (float) $numToken < -120 && $out !== '' && !str_ends_with($out, ' ')) {
                $out .= ' ';
            }
        }

        return [$out, $i];
    }

    /**
     * Decode a PDF hex string `<...>` (supports UTF-16BE with/without BOM and Latin/UTF-8 fallback).
     */
    protected function decodePdfHexString(string $hex): string
    {
        $cleaned = preg_replace('/\s+/', '', $hex) ?? '';
        if ($cleaned === '' || !ctype_xdigit($cleaned)) {
            return '';
        }

        if (strlen($cleaned) % 2 !== 0) {
            $cleaned .= '0';
        }

        $bin = @hex2bin($cleaned);
        if ($bin === false || $bin === '') {
            return '';
        }

        if (str_starts_with($bin, "\xFE\xFF")) {
            return mb_convert_encoding(substr($bin, 2), 'UTF-8', 'UTF-16BE');
        }

        // Heuristic for UTF-16BE without BOM (e.g. Arabic 0x06xx or ASCII 0x00xx)
        $byteLen = strlen($bin);
        if ($byteLen >= 2 && $byteLen % 2 === 0) {
            $utf16Like = false;
            for ($i = 0; $i < $byteLen; $i += 2) {
                $hi = ord($bin[$i]);
                if ($hi === 0x00 || $hi === 0x06) {
                    $utf16Like = true;
                    break;
                }
            }
            if ($utf16Like) {
                $decoded = @mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE');
                if (is_string($decoded) && $decoded !== '') {
                    return $decoded;
                }
            }
        }

        return $this->decodePdfByteString($bin);
    }

    /**
     * Decode PDF raw byte string into valid UTF-8.
     */
    protected function decodePdfByteString(string $bytes): string
    {
        if (str_starts_with($bytes, "\xFE\xFF")) {
            return mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
        }

        if (str_contains($bytes, "\0")) {
            $byteLen = strlen($bytes);
            if ($byteLen >= 2 && $byteLen % 2 === 0) {
                $decoded = @mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE');
                if (is_string($decoded) && $decoded !== '' && !str_contains($decoded, "\0")) {
                    return $decoded;
                }
            }
            $bytes = str_replace("\0", '', $bytes);
        }

        if (mb_check_encoding($bytes, 'UTF-8')) {
            return $bytes;
        }

        return mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1');
    }

    /**
     * Build minimal valid OOXML .docx binary in memory via temporary file.
     *
     * @throws Exception
     */
    protected function buildDocxBytes(string $text): string
    {
        $isArabic = (bool) preg_match('/\p{Arabic}/u', $text);
        $lines = preg_split('/\n/', $text) ?: [''];

        $paragraphsXml = '';
        foreach ($lines as $line) {
            $xmlSafe = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $line) ?? '';
            $escaped = htmlspecialchars($xmlSafe, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $pPr = $isArabic ? '<w:pPr><w:bidi/></w:pPr>' : '';
            $rPr = $isArabic ? '<w:rPr><w:rtl/></w:rPr>' : '';
            $paragraphsXml .= '<w:p>' . $pPr . '<w:r>' . $rPr . '<w:t xml:space="preserve">' . $escaped . '</w:t></w:r></w:p>';
        }

        $documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:body>' . $paragraphsXml . '<w:sectPr/></w:body>'
            . '</w:document>';

        $contentTypesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '</Types>';

        $relsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '</Relationships>';

        $tmpPath = tempnam(sys_get_temp_dir(), 'syakl_docx_');
        if ($tmpPath === false) {
            throw new Exception('Gagal membuat file sementara untuk ekspor DOCX.');
        }

        $zip = new ZipArchive();
        if ($zip->open($tmpPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpPath);
            throw new Exception('Gagal membangun arsip DOCX.');
        }

        try {
            $zip->addFromString('[Content_Types].xml', $contentTypesXml);
            $zip->addFromString('_rels/.rels', $relsXml);
            $zip->addFromString('word/document.xml', $documentXml);
            $zip->close();

            $bytes = file_get_contents($tmpPath);
            if ($bytes === false) {
                throw new Exception('Gagal membaca hasil ekspor DOCX.');
            }

            return $bytes;
        } finally {
            @unlink($tmpPath);
        }
    }

    /**
     * Decompress a PDF FlateDecode stream with strict output size limits to prevent decompression bombs.
     *
     * @throws Exception
     */
    protected function decompressPdfFlateStream(string $streamData, string $trimmedStreamData, int $maxLength): ?string
    {
        $exceededLimit = false;
        set_error_handler(static function (int $severity, string $message) use (&$exceededLimit): bool {
            if (stripos($message, 'insufficient memory') !== false) {
                $exceededLimit = true;
            }

            return true;
        });

        try {
            $candidates = [$streamData];
            if ($trimmedStreamData !== $streamData) {
                $candidates[] = $trimmedStreamData;
            }

            foreach ($candidates as $candidate) {
                $result = gzuncompress($candidate, $maxLength);
                if ($result !== false) {
                    if (strlen($result) > $maxLength) {
                        throw new Exception('Ukuran konten PDF terkompresi melebihi batas yang diizinkan.');
                    }

                    return $result;
                }
                if ($exceededLimit) {
                    throw new Exception('Ukuran konten PDF terkompresi melebihi batas yang diizinkan.');
                }
            }

            foreach ($candidates as $candidate) {
                $result = gzinflate($candidate, $maxLength);
                if ($result !== false) {
                    if (strlen($result) > $maxLength) {
                        throw new Exception('Ukuran konten PDF terkompresi melebihi batas yang diizinkan.');
                    }

                    return $result;
                }
                if ($exceededLimit) {
                    throw new Exception('Ukuran konten PDF terkompresi melebihi batas yang diizinkan.');
                }
            }

            return null;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Build PDF bytes via DomPDF with XSS-safe HTML escaping, disabled remote/PHP/JS execution, and Arabic RTL support.
     */
    protected function buildPdfBytes(string $text): string
    {
        $isArabic = (bool) preg_match('/\p{Arabic}/u', $text);
        $dir = $isArabic ? 'rtl' : 'ltr';
        $align = $isArabic ? 'right' : 'left';

        $lines = preg_split('/\n/', $text) ?: [''];
        $htmlParagraphs = '';
        foreach ($lines as $line) {
            $escaped = htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $htmlParagraphs .= '<p>' . ($escaped === '' ? '&nbsp;' : $escaped) . '</p>';
        }

        $html = '<!DOCTYPE html><html lang="' . ($isArabic ? 'ar' : 'en') . '" dir="' . $dir . '">'
            . '<head><meta charset="UTF-8"><style>'
            . 'body { font-family: "DejaVu Sans", sans-serif; font-size: 13pt; line-height: 1.7; direction: ' . $dir . '; text-align: ' . $align . '; margin: 28px; color: #1f2937; }'
            . 'p { margin: 0 0 10px 0; }'
            . '</style></head>'
            . '<body>' . $htmlParagraphs . '</body></html>';

        return Pdf::setOption([
            'isRemoteEnabled' => false,
            'isPhpEnabled' => false,
            'isJavascriptEnabled' => false,
        ])->loadHTML($html)->setPaper('a4', 'portrait')->output();
    }
}
