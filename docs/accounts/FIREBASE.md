# Accounts and kept progress on Firebase

Decided by the owner on 2026-12-24: accounts and notifications move to Firebase. Supabase keeps one job, the `quran` Edge Function (tafsir and recitation details). Accounts are optional and exist only in the Android app.

## What is where

| Part | Where |
|---|---|
| Sign-in: Google, or an email and a password | Firebase Authentication, project `madar-alhuda` |
| Progress a user agreed to keep | Firestore `(default)`, region `eur3` |
| Who may read or change it | `firebase/firestore.rules` |
| The app's side | `apps/mobile/lib/core/auth`, `lib/core/sync`, `lib/features/account` |

- `users/{uid}` holds a counter, and `users/{uid}/progress/{kind.item}` one document per item. The header of the rules file describes every field.
- The app talks to Firestore through its REST interface, 200 items in one step, and the same client runs in the tests against Google's emulator.
- It uses no transaction. Firestore refuses one to a signed-in user, before any rule is read, while the emulator allows it. Each step is written on condition that nothing it read has changed, and is read again when another phone was first.
- Nothing is uploaded before the user agrees, and an email account must first open the link sent to its address.
- A wrong password and an address without an account give the same answer.
- When Firestore's free daily allowance runs out, progress stays on the phone and is sent the next day.

## Deleting an account

In the app: Settings, Delete account and data. The user confirms who they are, the account's counter is closed, every item is deleted, then the sign-in account. Another phone that is still signed in cannot put anything back. If a step fails the user is told, keeping progress stops, and the deletion can be started again.

On request, without the app: the owner copies the User UID, deletes the user in Firebase Authentication, waits an hour for any open sign-in to end, then deletes the document `users/{uid}` with everything below it in Firestore. The support page in the dashboard lists these steps.

## The move from Supabase

- Users sign in again after the update, and are asked again before progress on the phone is uploaded. The app removes the old session from the phone.
- Old accounts and progress are still in Supabase. Nothing was deleted there, and **deleting an account in the new app does not reach the old copy**. The owner decides when it goes.
- `supabase/migrations/20261223090000_user_progress.sql` describes that old table and stays until then.

## Settings for a build

Five public values, as repository variables: `MADAR_FIREBASE_APP_ID`, `MADAR_FIREBASE_API_KEY`, `MADAR_FIREBASE_SENDER_ID`, `MADAR_FIREBASE_PROJECT_ID` and `MADAR_FIREBASE_WEB_CLIENT_ID` (the OAuth client of type 3, not the Android one).

- With all five, the app has accounts **and** instant notifications. With any missing it has neither, and everything else works.
- The Play workflow stops when one is missing, and checks that they are inside the finished bundle.
- The Dev build reads the same names with `MADAR_DEV_`. No `.dev` app is registered in Firebase, so the Dev build has no accounts yet.
- Google sign-in also needs the SHA-1 of each signing certificate in Firebase. The Play app-signing and upload certificates were added on 2026-12-24.

Google's sign-in libraries add three install-time permissions to the finished app: `USE_BIOMETRIC` and `USE_FINGERPRINT` (the phone may ask for a fingerprint before it hands over a saved sign-in) and `READ_GSERVICES`. None of them asks the user anything or gives the app data. Firebase Authentication also brings Google's reCAPTCHA library, which can check a suspicious email sign-in. Both belong in the review of the privacy policy and Data safety.

## Order of release

Each step waits for the owner.

1. Review and approve the new privacy policy and Play Data safety. The published policy still names Supabase, Google sign-in only, and an app that asks the server for news.
2. Deploy the rules: `cd firebase && firebase deploy --only firestore --project madar-alhuda`. Until then Firestore refuses everything.
3. Set the five variables, build for Play and test on a phone: Google, email, a full first upload, a second phone, deletion.
4. Decide about the old accounts in Supabase.

## Checks

**The emulator is more lenient than Google.** Version 9 passed every test here and saved nothing on a phone (2026-12-24): the emulator opens transactions for signed-in users, and does not count the other documents a rule reads (Google stops at 20 in one step). `firestore_sync_server_test.dart` answers as Google does, and a test keeps such reads out of the rule for items. A change to the rules or to this client is not done until a phone has saved to the real project.

```
cd firebase
firebase emulators:exec --only firestore --project demo-madar "cd ../apps/mobile && flutter test test/core/sync/firestore_rules_test.dart"
```

The emulator needs Java 21. Mobile CI runs the same command as **Account rules**. Without the emulator the tests are skipped.

The rules were read against Google's audit list (change after creation, source of authority, size limits, types, ownership). What remains open: one account can store many items, because rules cannot count documents; each is at most 64 KB and only its owner is affected.

## Registration

- **Identity and access.** `mobile-account`, private to its user. Guests can use the whole app.
- **Routes and languages.** `/settings/account` and `/settings/account/email` inside the app, Arabic and English.
- **Discovery.** No public page, feed, structured data or sitemap entry. The website has no sign-in and loads nothing from Google or Firebase.
- **Lifecycle.** Without the five values the app returns to guest use; progress stays on the phone.
