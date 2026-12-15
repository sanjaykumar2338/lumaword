<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Translation\PotentiallyTranslatedString;
use SimpleXMLElement;

class ValidSermonCompanionDocx implements ValidationRule
{
    private const REQUIRED_ENTRIES = ['[Content_Types].xml', '_rels/.rels', 'word/document.xml'];

    private const MAX_ARCHIVE_ENTRIES = 1000;

    public function __construct(private readonly int $maxKilobytes) {}

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! $value->isValid()) {
            $fail('The uploaded file is invalid.');

            return;
        }

        if (strtolower(pathinfo($value->getClientOriginalName(), PATHINFO_EXTENSION)) !== 'docx') {
            $fail('The uploaded file must be a DOCX document.');

            return;
        }

        if ($value->getSize() > $this->maxKilobytes * 1024) {
            $fail('The uploaded file is too large.');

            return;
        }

        try {
            $entries = class_exists(\ZipArchive::class)
                ? $this->readWithZipArchive($value->getPathname())
                : $this->readCentralDirectory($value->getPathname());
        } catch (\Throwable) {
            $entries = null;
        }

        if ($entries === null || ! $this->hasValidPackageStructure($entries)) {
            $fail('The uploaded file must be a valid DOCX document.');
        }
    }

    /** @return array<string, string>|null */
    private function readWithZipArchive(string $path): ?array
    {
        $archive = new \ZipArchive;
        if ($archive->open($path) !== true || $archive->numFiles > self::MAX_ARCHIVE_ENTRIES) {
            return null;
        }

        $entries = [];
        $uncompressedBytes = 0;
        for ($index = 0; $index < $archive->numFiles; $index++) {
            $name = $archive->getNameIndex($index);
            $stat = $archive->statIndex($index);
            if (! is_string($name) || ! is_array($stat) || ! $this->isSafeEntryName($name)) {
                $archive->close();

                return null;
            }

            if (isset($entries[$name]) || (($stat['flag'] ?? 0) & 1) !== 0) {
                $archive->close();

                return null;
            }

            $size = (int) ($stat['size'] ?? -1);
            $uncompressedBytes += $size;
            if ($size < 0 || $uncompressedBytes > $this->maximumUncompressedBytes()) {
                $archive->close();

                return null;
            }

            if (method_exists($archive, 'getExternalAttributesIndex')) {
                $opsys = 0;
                $attributes = 0;
                if ($archive->getExternalAttributesIndex($index, $opsys, $attributes)
                    && $opsys === \ZipArchive::OPSYS_UNIX
                    && (($attributes >> 16) & 0xF000) === 0xA000) {
                    $archive->close();

                    return null;
                }
            }

            if (in_array($name, self::REQUIRED_ENTRIES, true)) {
                $contents = $archive->getFromIndex($index);
                if (! is_string($contents)) {
                    $archive->close();

                    return null;
                }
                $entries[$name] = $contents;
            } else {
                $entries[$name] = '';
            }
        }

        $archive->close();

        return $entries;
    }

    /** @return array<string, string>|null */
    private function readCentralDirectory(string $path): ?array
    {
        $contents = file_get_contents($path);
        if (! is_string($contents)) {
            return null;
        }

        $end = strrpos($contents, "PK\x05\x06");
        if ($end === false || $end + 22 > strlen($contents)) {
            return null;
        }

        $disk = $this->readUInt16($contents, $end + 4);
        $directoryDisk = $this->readUInt16($contents, $end + 6);
        $entriesOnDisk = $this->readUInt16($contents, $end + 8);
        $entries = $this->readUInt16($contents, $end + 10);
        $directorySize = $this->readUInt32($contents, $end + 12);
        $directoryOffset = $this->readUInt32($contents, $end + 16);
        $commentLength = $this->readUInt16($contents, $end + 20);

        if ($disk !== 0 || $directoryDisk !== 0 || $entriesOnDisk !== $entries || $entries > self::MAX_ARCHIVE_ENTRIES
            || $directorySize === null || $directoryOffset === null || $commentLength === null
            || $end + 22 + $commentLength > strlen($contents)
            || $directoryOffset + $directorySize > strlen($contents)) {
            return null;
        }

        $result = [];
        $offset = $directoryOffset;
        $uncompressedBytes = 0;
        for ($index = 0; $index < $entries; $index++) {
            if (substr($contents, $offset, 4) !== "PK\x01\x02") {
                return null;
            }

            $flags = $this->readUInt16($contents, $offset + 8);
            $method = $this->readUInt16($contents, $offset + 10);
            $compressedSize = $this->readUInt32($contents, $offset + 20);
            $uncompressedSize = $this->readUInt32($contents, $offset + 24);
            $nameLength = $this->readUInt16($contents, $offset + 28);
            $extraLength = $this->readUInt16($contents, $offset + 30);
            $commentLength = $this->readUInt16($contents, $offset + 32);
            $localOffset = $this->readUInt32($contents, $offset + 42);

            if ($flags === null || $method === null || $compressedSize === null || $uncompressedSize === null
                || $nameLength === null || $extraLength === null || $commentLength === null || $localOffset === null
                || $compressedSize === 0xFFFFFFFF || $uncompressedSize === 0xFFFFFFFF || (($flags & 1) !== 0)) {
                return null;
            }

            $headerLength = 46 + $nameLength + $extraLength + $commentLength;
            if ($offset + $headerLength > strlen($contents)) {
                return null;
            }
            $name = substr($contents, $offset + 46, $nameLength);
            if (! $this->isSafeEntryName($name) || isset($result[$name])) {
                return null;
            }

            $uncompressedBytes += $uncompressedSize;
            if ($uncompressedBytes > $this->maximumUncompressedBytes()
                || substr($contents, $localOffset, 4) !== "PK\x03\x04") {
                return null;
            }

            $localNameLength = $this->readUInt16($contents, $localOffset + 26);
            $localExtraLength = $this->readUInt16($contents, $localOffset + 28);
            if ($localNameLength === null || $localExtraLength === null) {
                return null;
            }
            $dataOffset = $localOffset + 30 + $localNameLength + $localExtraLength;
            $localName = substr($contents, $localOffset + 30, $localNameLength);
            if ($localName !== $name || ! $this->isSafeEntryName($localName) || $dataOffset + $compressedSize > strlen($contents)) {
                return null;
            }

            if (in_array($name, self::REQUIRED_ENTRIES, true)) {
                $data = substr($contents, $dataOffset, $compressedSize);
                $result[$name] = match ($method) {
                    0 => $data,
                    8 => @gzinflate($data) ?: null,
                    default => null,
                };
                if (! is_string($result[$name])) {
                    return null;
                }
            } else {
                $result[$name] = '';
            }

            $offset += $headerLength;
        }

        return $offset === $directoryOffset + $directorySize ? $result : null;
    }

    /** @param array<string, string> $entries */
    private function hasValidPackageStructure(array $entries): bool
    {
        foreach (self::REQUIRED_ENTRIES as $required) {
            if (! array_key_exists($required, $entries)) {
                return false;
            }
        }

        $contentTypes = $this->xml($entries['[Content_Types].xml']);
        $relationships = $this->xml($entries['_rels/.rels']);
        $document = $this->xml($entries['word/document.xml']);
        $documentNamespaces = $document?->getNamespaces(true);
        if ($contentTypes === null || $relationships === null || $document === null
            || $document->getName() !== 'document'
            || ($documentNamespaces['w'] ?? null) !== 'http://schemas.openxmlformats.org/wordprocessingml/2006/main') {
            return false;
        }

        $contentTypes->registerXPathNamespace('ct', 'http://schemas.openxmlformats.org/package/2006/content-types');
        $contentTypeMatches = $contentTypes->xpath('//ct:Override[@PartName="/word/document.xml"]');
        if ($contentTypeMatches === [] || ! str_contains((string) ($contentTypeMatches[0]['ContentType'] ?? ''), '.document.main+xml')) {
            return false;
        }

        $relationships->registerXPathNamespace('rel', 'http://schemas.openxmlformats.org/package/2006/relationships');
        $relationshipMatches = $relationships->xpath('//rel:Relationship');

        return collect($relationshipMatches ?: [])->contains(function (SimpleXMLElement $relationship): bool {
            return str_ends_with((string) ($relationship['Type'] ?? ''), '/officeDocument')
                && in_array(ltrim((string) ($relationship['Target'] ?? ''), '/'), ['word/document.xml'], true);
        });
    }

    private function xml(string $contents): ?SimpleXMLElement
    {
        $xml = simplexml_load_string($contents, options: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        return $xml instanceof SimpleXMLElement ? $xml : null;
    }

    private function isSafeEntryName(string $name): bool
    {
        return $name !== '' && ! str_contains($name, "\0") && ! str_starts_with($name, '/')
            && ! str_starts_with($name, '\\') && ! in_array('..', explode('/', str_replace('\\', '/', $name)), true);
    }

    private function maximumUncompressedBytes(): int
    {
        return max(8 * 1024 * 1024, (int) config('sermon_companion.document.max_characters', 120000) * 16);
    }

    private function readUInt16(string $contents, int $offset): ?int
    {
        $value = unpack('v', substr($contents, $offset, 2));

        return $value === false ? null : $value[1];
    }

    private function readUInt32(string $contents, int $offset): ?int
    {
        $value = unpack('V', substr($contents, $offset, 4));

        return $value === false ? null : $value[1];
    }
}
