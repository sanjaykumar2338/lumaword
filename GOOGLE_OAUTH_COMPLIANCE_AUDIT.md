# Google OAuth Compliance Audit

Audit date: 2026-12-08
Scope: repository review of the Laravel YouTube OAuth/caption integration. Production configuration, Google Cloud project, OpenAI organization settings, scheduler host, and live reviewer account remain outside repository verification.

## Findings

| Requirement | Status | Evidence / finding |
|---|---|---|
| `youtube.force-ssl` is the minimum supported scope for caption retrieval | **PASS** | `app/Services/YoutubeApiClient.php` requests only `https://www.googleapis.com/auth/youtube.force-ssl`. Google documents this scope for both [`captions.list`](https://developers.google.com/youtube/data/reference/rest/v3/captions/list) and [`captions.download`](https://developers.google.com/youtube/data/reference/rest/v3/captions/download), alongside the broader partner scope. |
| Requested, granted, stored, and Google Cloud-configured scopes match | **NEEDS VERIFICATION** | Code validates the returned grant contains the required scope and stores the returned scope list (`YoutubeOAuthCallbackController`, `YoutubeApiClient`). The repository does not expose the Google Cloud OAuth consent-screen/configuration scopes or a production token grant. Verify the Cloud project contains exactly the scope in use, with no unneeded scopes, and that the production client ID matches `YOUTUBE_CLIENT_ID`. |
| Privacy policy covers Google data access, use, sharing/transfer, protection, retention, and deletion | **NEEDS VERIFICATION** | `resources/views/privacy.blade.php` now links the [Google Privacy Policy](https://policies.google.com/privacy), Google API/YouTube policies, and security settings; describes accessed data, purpose, provider transfer, token protection, caption retention, revocation, account deletion, and current limitations. Final operator identity, support mailbox, business address, backup/legal retention schedule, provider deletion timelines, and production storage locations remain unconfirmed. |
| Privacy consent is verified before YouTube authorization | **PASS** | `StartYoutubeConnectionRequest` requires `privacy_policy_accepted`; both web and mobile authorization-start endpoints reject missing consent before contacting Google and persist `youtube_privacy_accepted_at`. The web UI presents a required checkbox linked to the Privacy Policy. Targeted tests cover accepted and rejected web/mobile starts. |
| Terms and consent disclosures cover YouTube API use | **PASS** | `resources/views/terms.blade.php` links the YouTube Terms and API Services Terms; the web flow presents the YouTube-data consent checkbox before authorization. The mobile client must send `privacy_policy_accepted: true` to the API. |
| OAuth tokens are encrypted and not exposed | **PASS** | `YoutubeConnection` casts access and refresh tokens as `encrypted` and hides them. Tests assert database ciphertext and that the status response omits tokens. |
| OAuth ownership/channel validation prevents cross-account access | **PASS** | Callback resolves the authenticated user/state, obtains the authorized channel, and the fetch job requires the video channel ID to equal the connected channel ID. A different-channel refresh token is not reused. |
| User disconnect revokes Google authorization and removes local authorized data | **PASS** | `DELETE /api/v1/youtube/connection` calls Google revocation first, then deletes the connection and provider-caption studies. Tests cover success, user isolation, legacy cleanup, and failed revocation preservation. Confirm the production UI exposes this action clearly. |
| Account deletion revokes Google access and removes authorized data | **PASS** | `AccountController` revokes the connection before deleting the account; cascading deletion, consent timestamp deletion, and local storage cleanup are present. Repository tests cover the relevant account-deletion flow. Production backups, queues, logs, OpenAI-held data, and payment-provider records still require documented retention/deletion verification; active web subscriptions currently block account deletion pending cancellation. |
| YouTube caption data is deleted/refreshed within policy limits | **PASS** | `youtube:data-maintain` is scheduled daily with `withoutOverlapping`; provider captions are deleted at 29 days, and related studies/dependents are removed. `MaintainYoutubeDataTest` verifies the schedule and expiry behavior. Production scheduler execution remains unconfirmed. |
| Daily YouTube maintenance failures are logged and retried safely | **PASS** | `MaintainYoutubeData` logs warning context for authorization reconfirmation failures, returns failure when checks fail, and preserves data for retry. Targeted maintenance tests verify the transient-failure exit path. Production log shipping/alerting remains unconfirmed. |
| External Google revocation is detected and handled | **PASS** | Daily maintenance refreshes each stored authorization; `invalid_grant` deletes the connection and provider-caption studies. Transient failures preserve the connection and data for retry. |
| YouTube user deletion requests meet the seven-day requirement | **PASS** | In-app disconnect and account deletion are immediate local deletion paths, and the privacy/account-deletion pages explain Google-side revocation. Monitor support requests to guarantee completion within seven days. |
| OpenAI processing satisfies Google Limited Use / YouTube policy | **NEEDS VERIFICATION** | `config/services.php` now defaults `caption_ai_processing_enabled` to false and `.env.example` declares `YOUTUBE_CAPTION_AI_PROCESSING_ENABLED=false`. Provider captions are blocked before OpenAI notes, Ask LUMA, and devotional calls, while YouTube retrieval and pasted/uploaded sermon workflows remain available; targeted tests assert no outbound OpenAI requests. Earlier caption studies may already have been sent and the OpenAI organization retention/abuse-monitoring settings are not evidenced. Do not enable this flag until Google policy counsel/verification confirms the use of derived caption content, the privacy policy is final, and OpenAI contractual/settings evidence is recorded. |
| Reviewer can test OAuth/captions without a payment blocker | **NEEDS VERIFICATION** | Registration is public, YouTube connection routes require authentication but no Premium check, and sermon submission is not payment-gated; free AI allowances may still limit generated notes. No reviewer credentials, test channel/video, production URL, or Google OAuth test/production publishing status is in the repository. Provide a reviewer account and owned test video with downloadable captions, and verify the complete flow without requiring payment. |
| Production OAuth redirect, client, consent screen, and verification state are correct | **NEEDS VERIFICATION** | `.env.example` documents the client/redirect variables, but the live values, authorized redirect URI, OAuth consent-screen app name/support email/privacy URL, test users, publishing status, and verification submission are external to the repo. |

## Required fixes before submission

1. Finalize the operator identity, support contact, business address, backup/third-party retention periods, production storage locations, and deletion commitments in the privacy policy.
2. Export and retain evidence that Google Cloud's configured scopes exactly match the runtime scope, and verify production redirect URIs/client IDs.
3. Confirm a production scheduler/queue process runs `youtube:data-maintain` daily and document monitoring/alerting for failed revocation checks.
4. Inventory prior Google-derived caption transfers to OpenAI. Obtain the applicable OpenAI data-processing/retention settings and delete or remediate historical derivatives if required.
5. Keep caption-to-OpenAI processing disabled until the YouTube/Google Limited Use position is approved; if it is enabled, update disclosures, consent, retention/deletion handling, and reviewer evidence first.
6. Prepare a non-paying reviewer account, an owned channel/video with a downloadable caption, and a scripted test showing connect, retrieve, disconnect, account deletion, and external-revocation behavior.

## Remaining unconfirmed legal and business details

- Legal operator/entity name and business address.
- Support mailbox ownership, availability, and response process.
- Applicable jurisdiction, governing law, age threshold, and final legal review.
- Google Cloud OAuth consent-screen app name, support email, privacy-policy URL, authorized domains, publishing/testing status, and configured scopes.
- Production OAuth client ID/secret, redirect URI, scheduler/queue health, log retention, and alerting ownership.
- Hosting/storage regions, backup retention, disaster-recovery copies, and deletion propagation.
- OpenAI organization data-processing terms, abuse-monitoring/retention settings, prior Google-caption transfer inventory, and any required deletion requests.
- Payment-provider and legally required financial-record retention periods.
- Reviewer account, reviewer test channel/video, and confirmation that the complete flow is accessible without payment.

## AI safeguard deployment correction

`f5ed96f` included only the controller/lifecycle references to `services.youtube.caption_ai_processing_enabled`; the configuration key and provider-caption OpenAI guards were still uncommitted working-tree changes. The follow-up commit includes the configuration default, environment template, all provider-caption AI boundaries, manual-workflow preservation, and no-request regression tests. Production verification must confirm the deployed commit reports `config('services.youtube.caption_ai_processing_enabled')` as `false` after configuration cache refresh.

## Verification performed

Targeted PHPUnit suite: `20 tests, 122 assertions` passed:

`PublicLegalPagesTest`, `YoutubeConnectionControllerTest`, `MobileYoutubeConnectionTest`, and `MaintainYoutubeDataTest`.

### Correction after deployment review

The earlier PASS for maintenance was based on uncommitted working-tree files. `eef1d3e` contained the audit but did not contain `MaintainYoutubeData.php`, `YoutubeDataLifecycle.php`, or the `routes/console.php` schedule entry; therefore production did not have the command or schedule. This audit is corrected by the follow-up commit that includes those files and regression coverage. The repository result is verified locally; production execution still requires a post-deployment `artisan list` and `schedule:list` check.
## Policy references

- [YouTube API Services Developer Policies](https://developers.google.com/youtube/terms/developer-policies)
- [Google API Services User Data Policy](https://developers.google.com/terms/api-services-user-data-policy)
- [YouTube API Services Terms of Service](https://developers.google.com/youtube/terms/api-services-terms-of-service)
- [OpenAI API data controls](https://developers.openai.com/api/docs/guides/your-data)
