<?php

namespace App\Services;

use App\Models\SermonCompanion;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class SermonCompanionScriptureService
{
    public function __construct(private readonly BibleReaderService $reader) {}

    /** @return array<int, array{reference: string, translation: string, text: string}> */
    public function forCompanion(SermonCompanion $companion): array
    {
        $references = array_values(array_filter((array) ($companion->scripture_references ?? []), 'is_string'));

        if ($references === []) {
            $references = $this->suggestReferences($this->companionNotes($companion));
        }

        return $this->verify($references);
    }

    /** @param array<int, string> $references */
    public function verify(array $references): array
    {
        $verified = [];
        $invalid = [];
        $translation = (string) config('bible.default_translation');

        foreach (array_unique($references) as $reference) {
            $parsed = $this->reader->parseReference($reference);
            if ($parsed === null) {
                $invalid[] = $reference;

                continue;
            }

            try {
                $book = $this->reader->resolveBookId($translation, $parsed['book']);
                $passage = $this->reader->passage($translation, $book, $parsed['chapter'], $parsed['verse_start'], $parsed['verse_end']);
            } catch (InvalidArgumentException) {
                $invalid[] = $reference;

                continue;
            }

            $reference = $passage['book']['name'].' '.$passage['chapter'].':'.$passage['verse_start'];
            if ($passage['verse_end'] !== $passage['verse_start']) {
                $reference .= '-'.$passage['verse_end'];
            }
            $verified[] = [
                'reference' => $reference,
                'translation' => $passage['translation']['abbreviation'],
                'text' => collect($passage['verses'])->map(fn (array $verse): string => $verse['number'].' '.$verse['text'])->implode("\n"),
            ];
        }

        if ($verified === []) {
            $message = $invalid === []
                ? 'Add sermon notes with a clear biblical theme or provide a Scripture reference such as John 3:16 before generating companion content.'
                : 'No supplied Scripture references could be verified. Check the book, chapter, and verse range, then try again.';

            throw ValidationException::withMessages(['scripture_references' => $message]);
        }

        return $verified;
    }

    /** @return array<int, string> */
    private function suggestReferences(string $notes): array
    {
        $words = $this->keywords($notes);
        $matches = collect(config('scripture.passages', []))->mapWithKeys(function (array $passage, string $key) use ($words): array {
            $source = Str::lower((string) ($passage['reference'] ?? '').' '.(string) ($passage['text'] ?? ''));
            $score = collect($words)->sum(fn (string $word): int => Str::contains($source, $word) ? 1 : 0);

            return [$key => ['score' => $score, 'reference' => (string) ($passage['reference'] ?? '')]];
        })->filter(fn (array $match): bool => $match['score'] > 0);

        if ($matches->isEmpty()) {
            return [];
        }

        return $matches
            ->sortByDesc('score')
            ->map(fn (array $match): string => $match['reference'])
            ->take(3)
            ->values()
            ->all();
    }

    private function companionNotes(SermonCompanion $companion): string
    {
        return collect([
            $companion->confirmed_notes,
            $companion->personal_notes,
            ...(array) ($companion->key_takeaways ?? []),
            ...(array) ($companion->personal_reflections ?? []),
        ])->filter(fn (mixed $value): bool => is_string($value) && trim($value) !== '')
            ->implode("\n");
    }

    /** @return array<int, string> */
    private function keywords(string $notes): array
    {
        preg_match_all('/[\p{L}]{5,}/u', Str::lower($notes), $matches);

        $stopWords = [
            'about', 'after', 'again', 'being', 'could', 'every', 'from', 'have', 'their', 'there', 'these',
            'those', 'through', 'today', 'where', 'which', 'while', 'would', 'your',
        ];

        return collect($matches[0] ?? [])
            ->reject(fn (string $word): bool => in_array($word, $stopWords, true))
            ->unique()
            ->take(8)
            ->values()
            ->all();
    }
}
