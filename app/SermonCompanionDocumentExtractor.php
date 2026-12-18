<?php

namespace App;

use UnexpectedValueException;

class SermonCompanionDocumentExtractor
{
    public function extract(string $contents, string $originalName): string
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        $text = match ($extension) {
            'txt' => $this->extractTextFile($contents),
            'docx' => $this->extractDocx($contents),
            'pdf' => $this->extractPdf($contents),
            default => '',
        };

        $text = $this->normalizeUtf8($text);

        if ($text === '') {
            throw new UnexpectedValueException('Document text could not be extracted. Upload a text-based PDF, DOCX, or TXT file.');
        }

        if (mb_strlen($text) > (int) config('sermon_companion.document.max_characters', 120000)) {
            throw new UnexpectedValueException('The document is too long to process safely. Upload a shorter PDF, DOCX, or TXT file.');
        }

        return $text;
    }

    public function normalizeUtf8(string $text): string
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }

        if (! mb_check_encoding($text, 'UTF-8') && function_exists('iconv')) {
            $text = iconv('UTF-8', 'UTF-8//IGNORE', $text) ?: '';
        }

        return trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', ' ', $text) ?? '');
    }

    private function extractTextFile(string $contents): string
    {
        if (str_starts_with($contents, "\xFF\xFE")) {
            return mb_convert_encoding(substr($contents, 2), 'UTF-8', 'UTF-16LE');
        }

        if (str_starts_with($contents, "\xFE\xFF")) {
            return mb_convert_encoding(substr($contents, 2), 'UTF-8', 'UTF-16BE');
        }

        return str_starts_with($contents, "\xEF\xBB\xBF") ? substr($contents, 3) : $contents;
    }

    private function extractDocx(string $contents): string
    {
        $endOfCentralDirectory = strrpos($contents, "PK\x05\x06");

        if ($endOfCentralDirectory === false) {
            return '';
        }

        $directoryEntries = unpack('v', substr($contents, $endOfCentralDirectory + 10, 2))[1] ?? 0;
        $directoryOffset = unpack('V', substr($contents, $endOfCentralDirectory + 16, 4))[1] ?? 0;
        $offset = $directoryOffset;

        for ($entry = 0; $entry < $directoryEntries; $entry++) {
            if (substr($contents, $offset, 4) !== "PK\x01\x02") {
                break;
            }

            $compressedSize = unpack('V', substr($contents, $offset + 20, 4))[1] ?? 0;
            $uncompressedSize = unpack('V', substr($contents, $offset + 24, 4))[1] ?? 0;
            $nameLength = unpack('v', substr($contents, $offset + 28, 2))[1] ?? 0;
            $extraLength = unpack('v', substr($contents, $offset + 30, 2))[1] ?? 0;
            $commentLength = unpack('v', substr($contents, $offset + 32, 2))[1] ?? 0;
            $localOffset = unpack('V', substr($contents, $offset + 42, 4))[1] ?? 0;
            $method = unpack('v', substr($contents, $offset + 10, 2))[1] ?? 0;
            $name = substr($contents, $offset + 46, $nameLength);

            $offset += 46 + $nameLength + $extraLength + $commentLength;

            if ($name !== 'word/document.xml' || substr($contents, $localOffset, 4) !== "PK\x03\x04") {
                continue;
            }

            $localNameLength = unpack('v', substr($contents, $localOffset + 26, 2))[1] ?? 0;
            $localExtraLength = unpack('v', substr($contents, $localOffset + 28, 2))[1] ?? 0;
            $data = substr($contents, $localOffset + 30 + $localNameLength + $localExtraLength, $compressedSize);
            $xml = match ($method) {
                0 => $data,
                8 => @gzinflate($data),
                default => false,
            };

            if (! is_string($xml) || $xml === '' || $uncompressedSize === 0) {
                return '';
            }

            $document = simplexml_load_string($xml, options: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

            if ($document === false) {
                return '';
            }

            $document->registerXPathNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

            return collect($document->xpath('//w:t') ?: [])->map(fn (\SimpleXMLElement $node): string => (string) $node)->implode(' ');
        }

        return '';
    }

    private function extractPdf(string $contents): string
    {
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $contents, $streamMatches, PREG_OFFSET_CAPTURE);
        $streams = [];
        $toUnicodeMap = [];

        foreach ($streamMatches[1] ?? [] as [$stream, $streamOffset]) {
            $header = substr($contents, max(0, $streamOffset - 300), 300);
            if (str_contains($header, '/FlateDecode')) {
                $stream = @gzuncompress($stream) ?: @gzinflate($stream) ?: '';
            }
            $streams[] = $stream;
            $toUnicodeMap += $this->extractToUnicodeMap($stream);
        }

        if ($streams === []) {
            $streams = [$contents];
        }
        $text = '';

        foreach ($streams as $stream) {
            $text .= ' '.$this->extractPdfStream($stream, $toUnicodeMap);
        }

        return trim($text);
    }

    /** @param array<string, string> $toUnicodeMap */
    private function extractPdfStream(string $stream, array $toUnicodeMap = []): string
    {
        $text = '';
        preg_match_all('/BT(.*?)ET/s', $stream, $blocks);

        foreach ($blocks[1] ?? [] as $block) {
            preg_match_all('/\((.*?)\)/s', $block, $literalMatches);
            preg_match_all('/<([0-9A-Fa-f\s]+)>/s', $block, $hexMatches);

            foreach ($literalMatches[0] ?? [] as $value) {
                $text .= ' '.$this->decodePdfLiteral($value);
            }

            foreach ($hexMatches[0] ?? [] as $value) {
                $text .= ' '.$this->decodePdfHex($value, $toUnicodeMap);
            }
        }

        return $text;
    }

    private function decodePdfLiteral(string $value): string
    {
        $value = substr($value, 1, -1);
        $value = preg_replace_callback('/\\\\([0-7]{1,3})/', fn (array $match): string => chr(octdec($match[1])), $value) ?? $value;

        return strtr($value, ['\\n' => "\n", '\\r' => "\r", '\\t' => "\t", '\\b' => "\b", '\\f' => "\f", '\\(' => '(', '\\)' => ')', '\\\\' => '\\']);
    }

    /** @return array<string, string> */
    private function extractToUnicodeMap(string $stream): array
    {
        $map = [];
        preg_match('/beginbfchar(.*?)endbfchar/s', $stream, $charSection);
        preg_match_all('/<([0-9A-Fa-f]+)>\s+<([0-9A-Fa-f]+)>/', $charSection[1] ?? '', $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $source = $this->normalizePdfCode($match[1]);
            $destination = hex2bin($match[2]);

            if ($source !== '' && $destination !== false) {
                $map[$source] = mb_convert_encoding($destination, 'UTF-8', 'UTF-16BE');
            }
        }

        preg_match('/beginbfrange(.*?)endbfrange/s', $stream, $rangeSection);
        preg_match_all('/<([0-9A-Fa-f]+)>\s+<([0-9A-Fa-f]+)>\s+<([0-9A-Fa-f]+)>/', $rangeSection[1] ?? '', $ranges, PREG_SET_ORDER);

        foreach ($ranges as $range) {
            $start = hexdec($range[1]);
            $end = hexdec($range[2]);
            $destination = hexdec($range[3]);

            for ($code = $start; $code <= $end; $code++) {
                $map[$this->normalizePdfCode(dechex($code), strlen($range[1]))] = mb_convert_encoding(pack('n', $destination + $code - $start), 'UTF-8', 'UTF-16BE');
            }
        }

        return $map;
    }

    private function normalizePdfCode(string $hex, ?int $length = null): string
    {
        $hex = strtoupper($hex);

        if ($length !== null) {
            $hex = str_pad($hex, $length, '0', STR_PAD_LEFT);
        }

        return $hex;
    }

    /** @param array<string, string> $toUnicodeMap */
    private function decodePdfHex(string $value, array $toUnicodeMap = []): string
    {
        $hex = preg_replace('/\s+/', '', substr($value, 1, -1)) ?? '';

        if (strlen($hex) % 2 !== 0) {
            $hex .= '0';
        }

        if ($toUnicodeMap !== []) {
            $decoded = '';
            $codeLength = max(array_map('strlen', array_keys($toUnicodeMap)));
            $codeLength += $codeLength % 2;

            for ($offset = 0; $offset < strlen($hex); $offset += $codeLength) {
                $code = substr($hex, $offset, $codeLength);
                $decoded .= $toUnicodeMap[$this->normalizePdfCode($code)] ?? (hex2bin($code) ?: '');
            }

            return $decoded;
        }

        return hex2bin($hex) ?: '';
    }
}
