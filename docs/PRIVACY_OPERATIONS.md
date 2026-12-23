# Madar Al-Huda privacy operations

Public policy: https://quran.abdulrahmanalsaeed.com/privacy/

Public deletion request: https://quran.abdulrahmanalsaeed.com/privacy/#request

The bilingual web page submits privacy requests to the existing private feedback inbox, tagged [Privacy request: ...]. This is a request intake, not automatic account deletion.

Owner responsibilities before public Play release:
- Review the text and verify the developer identity and data disclosures against the production app and providers.
- Review the privacy request inbox regularly; acknowledge and verify ownership via the account's established email, never request passwords or one-time codes.
- For verified account deletion, delete the corresponding Supabase Auth user and associated account records using authorized admin access; remove related feedback and attachments when identifiable and requested. Do not delete the person's Google account. Document any retention required for security/legal reasons, and rotate backups according to an approved retention schedule. Do not treat sign-out as deletion.
- Confirm a working contact mechanism and establish response and retention procedures. Do not claim automated account deletion or completed requests until the actual deletion is verified.
- Test the public form and settings links with a dedicated test account before Play submission. Complete Data safety separately based on actual production behavior.

## Progress kept in an account

Since 2026-12-23 a signed-in user can agree to keep their progress in their account. The table is `public.user_progress` (migration `20261223090000_user_progress.sql`); row-level security limits each account to its own rows. The consent page lists what is uploaded, and the source of truth for that list is `apps/mobile/lib/features/account/application/sync_sources.dart`. Anything added there needs the consent page, the public policy and Play Data safety updated first.

- In the app, Settings > Delete account and data calls `public.delete_my_account()`, which deletes the Supabase Auth user; the foreign key removes every progress row with it. Feedback reports are separate and still handled by request.
- A web request without the app is handled as above: deleting the Auth user in the Supabase dashboard is enough to remove the progress.
- Progress can reveal religious practice. Do not query, export or analyze it. Operator access is for deletion requests and incidents only.

## With the support centre (M6, not deployed yet)

When `MADAR_M6=1`, each privacy request has its own case in the dashboard: ownership by a code sent to the account's own address, the deletion steps, and a proof without personal data. See `docs/admin-platform/M6_07_SUPPORT.md`.

- The dashboard does not reach Supabase. The owner deletes the Auth user there and records the result.
- Backup copies made earlier still hold what was deleted. They are recorded as remaining, never as deleted. After restoring an old copy, repeat the finished deletions.
- Automatic deletion (pictures and contact 90 days after closing, text after 12 months) stays off until a policy that states both times is approved and in force, and the owner sets `MADAR_SUPPORT_RETENTION=1`.
