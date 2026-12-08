<?php

namespace Tests\Feature\Services;

use App\Contracts\SermonQuestionAnswerer;
use App\Models\Sermon;
use App\Models\User;
use App\Services\AiUsageService;
use App\Services\AskSermonQuestion;
use App\Services\OpenAiDevotionalGenerator;
use App\Services\OpenAiSermonQuestionAnswerer;
use App\Services\OpenAiSermonService;
use App\Services\SermonNotesSchema;
use App\Services\SermonTranscriptContextSelector;
use App\TranscriptSource;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class YoutubeCaptionAiRestrictionTest extends TestCase
{
    public function test_all_sermon_ai_boundaries_reject_google_derived_captions_without_sending_http(): void
    {
        config(['services.youtube.caption_ai_processing_enabled' => false]);
        Http::preventStrayRequests();
        $sermon = new Sermon([
            'title' => 'Owned caption',
            'transcript' => str_repeat('Authorized caption text. ', 20),
            'transcript_source' => TranscriptSource::Provider,
        ]);
        $sermon->id = 42;
        $operations = [
            fn () => (new OpenAiSermonService(new SermonNotesSchema))->analyze($sermon),
            fn () => (new OpenAiSermonQuestionAnswerer(new SermonTranscriptContextSelector))->answer($sermon, 'What happened?', collect(), 'request-1'),
            fn () => (new OpenAiDevotionalGenerator)->generate(config('scripture.passages.psalm-23'), $sermon),
        ];

        foreach ($operations as $operation) {
            try {
                $operation();
                $this->fail('Expected the Google-derived caption transfer to be blocked.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('paused pending policy review', $exception->getMessage());
            }
        }

        Http::assertNothingSent();
    }

    public function test_ask_luma_rejects_google_derived_captions_before_reserving_or_sending(): void
    {
        config(['services.youtube.caption_ai_processing_enabled' => false]);
        Http::preventStrayRequests();
        $answerer = $this->mock(SermonQuestionAnswerer::class);
        $answerer->shouldNotReceive('answer');
        $sermon = new Sermon([
            'transcript' => str_repeat('Authorized caption text. ', 20),
            'transcript_source' => TranscriptSource::Provider,
        ]);

        try {
            (new AskSermonQuestion($answerer, app(AiUsageService::class)))->handle(
                User::factory()->make(), $sermon, 'What happened?', 'request-2',
            );
            $this->fail('Expected Ask Luma to be blocked for Google-derived captions.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
            $this->assertStringContainsString('paused pending policy review', $exception->getMessage());
        }

        Http::assertNothingSent();
    }
}
