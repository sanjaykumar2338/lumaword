# LUMA public pages and Google OAuth verification review

Prepared December 4, 2026. This is an implementation review, not an approved legal policy or a Google submission. Do not deploy the draft legal pages or submit verification until the owner approves the items below.

## Public page audit

| Path | Before | Prepared implementation |
| --- | --- | --- |
| `/` | React landing page; the initial HTML was an empty application mount | Existing landing page expanded with Sermon Companion, authorized YouTube, audio and handwritten note processing, plus four footer links. Initial HTML now contains meaningful fallback content. |
| `/privacy` | React catchall rendered a Not Found page | Public, server rendered Privacy Policy draft. |
| `/terms` | React catchall rendered a Not Found page | Public, server rendered Terms draft. |
| `/account-deletion` | React catchall rendered a Not Found page | Public, server rendered account deletion instructions. |
| `/support` | No public support route | Public support information page. |

The legal views state that they are pending operator approval. They use the existing LUMA mark and color palette. The proposed operator is **The Randy C Mays Group, LLC**; this has not been confirmed as the legal entity. The proposed public email is **support@lumaword.app**; mailbox ownership and delivery have not been verified.

## Implementation findings

- **OAuth scope:** `https://www.googleapis.com/auth/youtube.force-ssl` is requested in `YoutubeApiClient::authorizationUrl()`, with offline access and consent. The callback requires that scope and a refresh token. It is used to look up the user's channel, check the video's owning channel, list captions, and download a permitted caption as VTT. Google's [caption download reference](https://developers.google.com/youtube/data/reference/rest/v3/captions/download) lists `youtube.force-ssl` and `youtubepartner`; `youtubepartner` is broader, so no narrower supported caption download scope was identified. Do not change the scope without an explicit product and verification review.
- **Connection:** A signed-in user connects from the sermon submission flow. The callback saves channel ID/title, scope, encrypted access and refresh tokens, and expiration. No Google profile, email, or Google Sign-In scope is requested.
- **Processing:** The app requires the connected channel to own the video and a serving, downloadable caption. It stores the video ID, caption ID, retrieval time, and transcript. `OpenAiSermonService` sends the transcript to OpenAI to generate notes. This is a transfer of Google-derived data to a third party and must be explicitly disclosed and checked against Google's [Limited Use policy](https://developers.google.com/terms/api-services-user-data-policy) and [YouTube Developer Policies](https://developers.google.com/youtube/terms/developer-policies). The current code does not establish OpenAI's retention or training terms; obtain the actual contract and configuration before making such claims.
- **Disconnect and deletion:** Account settings now offers YouTube disconnect. It calls Google's [revocation endpoint](https://developers.google.com/identity/protocols/oauth2/web-server#tokenrevoke), deletes the local connection, and deletes sermons whose transcript came from YouTube, including their dependent study records. The new web deletion form asks for the current password and `DELETE`. The existing authenticated mobile API still accepts `DELETE` alone to preserve its contract, and validates a password if supplied. Deletion rejects an active web subscription, revokes the connected Google token, deletes account linked database records, and removes local sermon and companion upload directories. Store subscriptions must be cancelled in Apple or Google separately.
- **Retention:** There is no scheduled purge or refresh for stored YouTube caption data after 30 days, nor periodic authorization reconfirmation to detect revocation in Google account settings. Those are **verification blockers** under the [YouTube storage and revocation rules](https://developers.google.com/youtube/terms/developer-policies). There is no documented backup retention period. Payment provider retention and legally required record retention are unknown.
- **Operational limits:** File cleanup occurs after the database transaction; a storage failure could leave orphaned files. The exact production storage disk, backup process, deletion monitoring, and third-party deletion process need an operational audit. The proposed support address is now shown on public pages, but mailbox ownership and successful delivery must be confirmed before store or verification submission.

## Owner approval required before publication

1. Confirm the legal operator, that `support@lumaword.app` is the official monitored support mailbox, business address, applicable jurisdiction, minimum age, and legal contact wording. Test receipt and response for an unauthenticated deletion request.
2. Approve the Privacy Policy and Terms, including subscription renewal, cancellation, refund, liability, children's privacy, and data rights wording with qualified counsel.
3. Confirm actual backup, security log, payment, provider, and legal retention periods. The current pages deliberately avoid numerical claims not supported by implementation.
4. Confirm the OpenAI agreement and settings for Google-derived caption data, including permitted transfers, retention, training, and deletion. Obtain policy or legal review of generated notes derived from YouTube API data.
5. Implement 30-day YouTube data refresh or purge and periodic consent reconfirmation; verify external Google revocations delete API data within the required period. Ensure provider-derived material in any other feature is covered.
6. Confirm the final OAuth consent screen application name, domain ownership, authorized redirect URI, scope explanation, and branding match LUMA and the approved public pages.

## Suggested Google verification demonstration video

Record a new video from the production-like environment after the blockers are resolved. Show the public homepage and approved Privacy Policy; sign in to LUMA; open sermon submission; choose a YouTube video owned by the demonstrator's channel; start the connection and show the Google consent screen with `youtube.force-ssl`; return to LUMA; show the connected channel; retrieve a permitted caption and the resulting notes; explain that the transcript is sent to OpenAI; then disconnect in Account settings and show that the connection and retrieved study are removed. Show the approved account deletion path separately. Do not expose real tokens, client secrets, or private sermon content in the recording.

## Verification record

- Public route and deletion tests pass; the full Laravel suite passes: 226 tests, 1,092 assertions.
- `npm run typecheck` and the Vite production build pass. Laravel Pint and `git diff --check` pass.
- Desktop and mobile visual inspection remains unverified because the browser preview host was unavailable. The public views and footer use responsive Tailwind classes; test them visually before deployment.
