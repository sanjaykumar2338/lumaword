# YouTube backend fix report

## Findings and root cause

The production symptom for sermon 21 proves that the queue job reached a `YoutubeAuthorizationException`; it does **not** identify which Google request failed. Before this fix, the client converted every YouTube API 403 into that exception, including `captions.download` permission failures. Google permits caption listing separately from downloading and requires permission to edit the video's captions for download. Thus the prior “reconnect” message could be false even with a valid OAuth token. The supplied production data contains no Google HTTP status, error reason, response body, or channel ID for sermon 21, so the exact production-side Google rejection cannot be established from this checkout. No live caption download was performed. The backend now logs the operation, HTTP status, and safe Google error reason without tokens, codes, or response bodies so a subsequent failure can be identified.

The account picker was absent because OAuth used `prompt=consent` alone. A successful callback previously could reuse a refresh token from a *different* channel when Google omitted a new refresh token. The callback now requests `select_account consent`, requires the `youtube.force-ssl` scope and an offline refresh token, and reuses a stored refresh token only for the same channel. Expired access tokens are refreshed before API calls; a 401 also forces one refresh and retry. A refresh response without a `scope` field preserves the connection's recorded scopes.

Sermon 22's missing model was a separate queue failure. Both `FetchYoutubeTranscript` and `ProcessSermon` now exit when the sermon has been deleted; `ProcessSermon` also releases an existing usage reservation. The website login 500 came from an API route calling `$request->session()` when no stateful Sanctum session was attached. The unchanged `/api/v1/auth/login` URL now uses Laravel's `web` middleware, which always attaches a session. The website API client already obtains a CSRF cookie before mutations.

## Caption and notes behavior

The retrieval job verifies that the video belongs to the connected channel, lists current serving caption tracks on every attempt, and downloads a selected track with the owner's OAuth token. A caption download permission 403 now produces a specific caption-access message; token/insufficient-scope failures still request reconnection. Quota and rate-limit 403 errors remain retryable. Successfully downloaded text is stored with `transcript_source=provider` and `provider_retrieved_at` before the length check. If it meets the configured 200-character minimum, `ProcessSermon` is queued for notes generation. If it is shorter, the sermon is `awaiting_transcript`, the downloaded text remains visible, and notes are not queued. A manual process request for that short provider transcript returns 422. The 11-second test video cannot establish notes generation even if its captions are retrieved successfully.

## Google Cloud Console and deployment checks

- Confirm the production OAuth client is a **Web application** with the exact authorized redirect URI represented by `YOUTUBE_REDIRECT_URI` (including scheme, host, and `/api/v1/youtube/callback`). The configured local keys are present, but their correctness and production values cannot be verified here. No credentials were changed.
- Enable YouTube Data API v3 in the same Google Cloud project. Configure the OAuth consent screen for `https://www.googleapis.com/auth/youtube.force-ssl`, the appropriate audience and test users or publishing status. Google may expire test-user authorizations after seven days while an app is in Testing mode.
- Reconnect from the website, select the Google account that can edit the video's captions, and confirm the returned channel is the video's owner. A publicly viewable video or caption list alone does not grant caption download permission.
- After an approved backend deployment, check the new `YouTube request rejected.` log entry if sermon 21 still fails. Its `operation`, `http_status`, and `reason` will distinguish token refresh, channel, list, and download failures. Then retry sermon 21 with the existing process endpoint. Do not retry deleted sermon 22.

Google references: [OAuth web server flow](https://developers.google.com/identity/protocols/oauth2/web-server), [caption list](https://developers.google.com/youtube/data/reference/rest/v3/captions/list), [caption download](https://developers.google.com/youtube/data/reference/rest/v3/captions/download), [caption errors](https://developers.google.com/youtube/data/reference/rest/v3/errors).

## API contract for Flutter integration

All JSON sermon endpoints require an authenticated user. The current YouTube OAuth start and callback use a **website session and CSRF cookie**; they do not accept a mobile bearer token as a substitute for that browser session. Flutter can use the existing mobile bearer token for sermon endpoints, but connecting YouTube requires a signed-in website browser session until a mobile OAuth handoff is designed and implemented. No Flutter source was changed.

| Request | Success | Actionable failure |
| --- | --- | --- |
| `GET /api/v1/youtube/connection` | `200 {configured, connected, channel: {id, title} \| null}` | `401` if unauthenticated. No tokens are exposed. |
| `POST /api/v1/youtube/connection` (website session, CSRF) | `200 {authorization_url}`; open that URL in the same browser session | `503 {message}` if OAuth is not configured; `401` if signed out. |
| `GET /api/v1/youtube/callback?state=...&code=...` (Google redirect) | Redirect to `/sermons/new?youtube=connected` | Redirect with `youtube=connection_failed` for denied, invalid, or incomplete authorization. |
| `DELETE /api/v1/youtube/connection` | `200 {message}` | `401` if unauthenticated. Disconnect does not delete sermons. |
| `POST /api/v1/sermons` with JSON `{source_type:"url", source_url:"https://youtu.be/7RPZ1cDsX5k"}` | `201 {data:{id, processing_status, processing_error, ...}, message}`. `retrieving_transcript` means queued, not completed; without a YouTube connection, `awaiting_transcript` includes a connect-and-retry instruction. | `422 {message, errors:{source_url:[...]}}` for an invalid video URL. |
| `POST /api/v1/sermons/{id}/process` | `200 {data:{processing_status,...}, message}`. Use this same sermon ID after reconnecting. | `422 {message, errors:{sermon:[...]}}` for no connection, short provider caption, or processing limits; `403` for another user's sermon; `404` after deletion. |
| `GET /api/v1/sermons/{id}/status` | `200 {data:{id, processing_status, processing_error, processed_at}}` | `403` for another user's sermon; `404` after deletion. |

Poll status until `completed`, `awaiting_transcript`, or `failed`. For `awaiting_transcript`, display `processing_error` and offer reconnect, a fuller pasted transcript, or authorized media as appropriate. `has_transcript=true` with `awaiting_transcript` means caption retrieval succeeded but the text did not meet the notes minimum. The notes endpoint should be used only when `completed`.

## Verification

The initial targeted run passed 47 tests with 202 assertions. The final full Laravel suite passed 222 tests with 1,057 assertions. An unrelated test file was already deleted in the working tree before this task and was not included in the commit or this suite run. Pint passed. HTTP fakes cover caption retrieval to notes queueing, short captions, permission errors, token refresh, callback and disconnection, retry after reconnect, deleted sermons, and website login without an Origin header. These tests do not prove that Google will authorize a live download of the supplied video. No production credentials or Flutter files were changed, and no deployment was performed.
