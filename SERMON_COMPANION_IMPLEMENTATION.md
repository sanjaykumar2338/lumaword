# Sermon Companion Backend

## Implemented

Sermon Companion is an additive authenticated API under `/api/v1/sermon-companions`. It supports written notes, optional speaker/church/date/reference metadata, private image/audio attachments, reviewable extracted text fields, five- or seven-day devotional plans, devotional completion progress, private journal autosave, and Scripture memory practice persistence.

Attachments are stored on the non-public `local` disk and dispatched to `ProcessSermonCompanionAttachment`. The processor uses the configured OpenAI Responses vision model for images and the existing OpenAI transcription configuration for audio. Extraction never fills unreadable text silently; failures are persisted as safe user-facing processing errors.

Sunday in One Page recap and devotional generation run through unique queued jobs. OpenAI receives only bounded, tagged source material. The server validates structured JSON, verifies all Scripture references through `BibleReaderService`, and inserts Bible text from the configured public-domain translation; model output can never replace verified Scripture text. Memory cards use OpenAI-selected blank words, while the verse text and answer words are checked against the verified passage before persistence.

## API endpoints

- `GET|POST /api/v1/sermon-companions`
- `GET|PATCH|DELETE /api/v1/sermon-companions/{sermon_companion}`
- `POST /api/v1/sermon-companions/{sermon_companion}/recap` — returns `202` and queues Sunday in One Page generation; accepts `Idempotency-Key`.
- `POST /api/v1/sermon-companions/{sermon_companion}/attachments` (`kind=image|audio`, multipart `file`)
- `POST /api/v1/sermon-companions/{sermon_companion}/devotional-plans` (`days_count=5|7`) — returns `202` while the AI job runs; accepts `Idempotency-Key`.
- `GET /api/v1/sermon-companion-plans/{plan}/days`
- `POST /api/v1/sermon-companion-days/{day}/complete`
- `GET|POST /api/v1/sermon-companions/{sermon_companion}/journal`
- `DELETE /api/v1/sermon-companion-journal/{entry}`
- `GET /api/v1/sermon-companions/{sermon_companion}/memory-cards`
- `POST /api/v1/sermon-companion-memory-cards/{memory_card}/answers` — submit ordered answers for server-side scoring.
- `POST /api/v1/sermon-companion-memory-cards/{memory_card}/practice` — legacy alias; now requires the same `answers` payload.

Companion detail responses expose `status` values including `awaiting_review`, `extracting_notes`, `generating_recap`, `completed`, and `failed`. Plan responses expose `status` values `queued`, `generating`, `completed`, and `failed`. Flutter should poll the detail or plan endpoint after a `202` response and display `processing_error` when status is `failed`.

Example recap request:

```http
POST /api/v1/sermon-companions/42/recap
Idempotency-Key: recap-42-v1
Authorization: Bearer <token>
```

Example queued response:

```json
{"data":{"id":42,"status":"generating_recap","recap":null},"message":"Sunday in One Page recap queued for generation."}
```

Example devotional day fields are `day_number`, `title`, `theme`, `scripture_reference`, `translation`, `scripture_text`, `reflection`, `reflection_question`, `practical_application`, `prayer`, and `completed_at`.

Journal autosave accepts `entry_type` (`reflection`, `journal`, `prayer`, `application`, or `midweek_check_in`), `content`, optional `devotional_day_id`, and a stable `client_key`. Reusing the same owner, companion, day, type, and client key updates the existing row.

Journal writes accept `client_key` and use a database uniqueness constraint for autosave idempotency. All records enforce authenticated ownership in the request/controller boundary.

## Database changes

Ten additive tables/migrations are now used: companions, attachments, devotional plans, devotional days, progress, journal entries, memory cards, memory practice, reminder deliveries, and notification preference fields. Foreign keys cascade from the companion and user records; private attachment paths are hidden from resources. Reminder deliveries have a unique plan/kind/date key to prevent duplicates under concurrent scheduler runs.

## Configuration

Existing `OPENAI_API_KEY`, `OPENAI_BASE_URL`, `OPENAI_MODEL`, `OPENAI_TIMEOUT`, and `OPENAI_TRANSCRIPTION_MODEL` are reused. Optional `OPENAI_VISION_MODEL` selects the vision-capable model. `SERMON_COMPANION_MAX_UPLOAD_KB` defaults to `25600`; `SERMON_COMPANION_MAX_OUTPUT_TOKENS` defaults to `5000`. Companion AI usage is controlled by the `sermon_companion` entitlement feature. Run a queue worker in production, for example `php artisan queue:work --tries=3`.

Mobile notification preferences now include `sermon_companion_reminders` and `sermon_companion_midweek_check_ins`, alongside the existing `reminder_time` and `timezone`. The scheduler command is `app:dispatch-sermon-companion-reminders`, registered every minute with overlap protection. It queues daily reminders for the current incomplete day and one midweek check-in after at least two completed days. Delivery uses the existing Firebase/native and Web Push gateways; no delivery is claimed unless credentials are configured.

The 28–30 November Android QA observed live production image extraction, recap, plans, memory cards, and successful WAV transcription; the remaining live audit limits are below. Firebase/APNs and Web Push delivery were outside this backend task. No YouTube audio downloading or transcript scraping was added.

## Release follow-up API contract (30 November 2026)

All endpoints below require the existing bearer authentication and ownership checks.

Memory practice accepts one nonempty string per visible `____`, in reading order (maximum eight blanks, maximum 100 characters per answer):

```http
POST /api/v1/sermon-companion-memory-cards/17/answers
Authorization: Bearer <token>
Content-Type: application/json

{"answers":[" For! "," god. "]}
```

```json
{"data":{"correct":true,"blank_results":[true,true],"attempts":2,"completed":true}}
```

`correct` describes this attempt; `completed` remains true once a correct attempt has completed the card. Incorrect attempts return HTTP 200 with `correct:false`, per-blank booleans and an incremented attempt count. Missing answers, wrong count, blank entries, and strings over 100 characters return HTTP 422 with `errors.answers` or `errors.answers.N`; no attempt is recorded. The comparison ignores case, whitespace runs, and punctuation, but keeps letters and digits in order. HTTP 401 and 403 retain the existing authentication and owner behavior. `GET .../memory-cards` no longer exposes `correct_answers`; `verse_text` is `null` until the card has been completed. Flutter must render `fill_in_blank.text`, collect the ordered answers, submit them, and use `data.correct`/`data.completed`. The old `completed` boolean checkbox is intentionally rejected with HTTP 422, so existing mobile builds need an update before memory completion works. The legacy `/practice` path accepts the new answer payload for clients able to change their request body without changing the URL.

Audio attachment upload accepts optional `language`, a lowercase two-letter ISO 639-1 code, in addition to `kind=audio` and multipart `file`. The older sermon creation and media upload requests accept optional `transcript_language` with the same format. The selected language is forwarded to transcription; omitted language keeps automatic detection. Existing uploads without a language field remain valid. The configured transcription model and credentials are unchanged. An empty transcript now ends the job with a user-facing failed status and recording guidance; it is not retried automatically. Successful raw text stays in the attachment's `extracted_text`, while corrected text stays in the Companion's `confirmed_notes`. The older sermon workflow similarly retains its transcript review/submission path.

The older `POST /api/v1/sermons/{sermon}/devotional` now has an independent ten-requests-per-minute abuse limit. The existing three-per-day generation throttle still applies to new generation, but is skipped when the user already owns a devotional for that sermon, so a free duplicate request can return the saved result. Both throttle 429 responses are JSON with a specific `message`, numeric `retry_after` seconds, and the `Retry-After` header. New generation also requires the monthly `devotional` AI entitlement and system cost protection. Requests for the same sermon reuse the stored devotional (`meta.reused:true`); the existing per-sermon cache lock protects concurrent generation.

## Verification limits and model review

The local database contains no generated five- or seven-day plans, so the actual production paragraphs for every day could not be audited here. Tests exercise all five and all seven stored day slots, verified Bible text, required content fields, and progress ownership with mocked AI output; they do not count as live content verification. A production content audit still needs read-only access to those generated plan records and the submitted notes. Scripture text is inserted from `BibleReaderService`, but semantic grounding of every AI reflection, question, application, and prayer requires human review.

The Samsung QA reports successful 16 kHz mono PCM WAV transcription from a clear recording and failures from a much quieter recording. This points to input level as a plausible contributor, not a proven cause. Repeated and wrong words remain an observed model/output accuracy issue. The server does not rewrite or infer missing speech. A controlled comparison using the same consented audio and a human reference transcript is needed before changing models. [OpenAI's current file-transcription guide](https://developers.openai.com/api/docs/guides/speech-to-text) recommends `gpt-transcribe` and states that the current `gpt-4o-mini-transcribe` model is deprecated with a 26 February 2027 shutdown date. The [published price table](https://developers.openai.com/api/docs/pricing) estimates `gpt-4o-mini-transcribe` at $0.003/minute, `gpt-transcribe` at $0.0045/minute (about 50% more), and `gpt-4o-transcribe` at $0.006/minute (about twice as much). These are estimates; actual token and usage charges should be checked before approval. No paid live comparison or production model change was made.

## Verification

- Companion API, AI, progress, and reminder regression tests cover mocked OpenAI responses, verified Bible text, five- and seven-day plans, memory cards, idempotent journal writes, completion progress, and reminder deduplication.
- Full PHPUnit suite on 30 November 2026: 212 tests passed, 1,014 assertions. This checkout already had one unrelated deleted test file when work began; it was left untouched. Pint, PHP syntax checks for all 25 changed/new PHP files, and `git diff --check` passed. Test database creation exercised the additive attachment-language migration; production migration was not run.
- Laravel Pint and PHP syntax checks passed.

The Flutter project was not modified. Flutter should call the resource endpoints above, poll attachment/companion status via the companion detail endpoint, send a stable `client_key` for autosave entries, and treat `202` as queued rather than completed.
