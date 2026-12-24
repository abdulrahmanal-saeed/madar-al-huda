import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/auth/account_auth.dart';
import 'package:madar_al_huda/core/auth/firebase_account_auth.dart';
import 'package:madar_al_huda/core/localization/generated/app_localizations.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/fake_auth.dart';
import '../../helpers/pump_app.dart';

void main() {
  final en = lookupAppLocalizations(const Locale('en'));

  Future<FakeAuth> open(
    WidgetTester tester, {
    String location = '/settings',
    String language = 'en',
    double textScale = 1,
    Size size = const Size(412, 3200),
  }) async {
    final auth = FakeAuth();
    addTearDown(auth.events.close);
    tester.platformDispatcher.textScaleFactorTestValue = textScale;
    addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
    await pumpMadarApp(
      tester,
      size: size,
      initialLocation: location,
      deviceLocales: [Locale(language)],
      additionalOverrides: [accountAuthProvider.overrideWithValue(auth)],
    );
    return auth;
  }

  Future<void> tap(WidgetTester tester, Finder button) async {
    await tester.ensureVisible(button);
    await tester.tap(button);
    await tester.pumpAndSettle();
  }

  testWidgets('settings follow signing in with Google and out', (tester) async {
    final auth = await open(tester);
    final signIn = find.text(en.settingsGoogleSignIn);
    expect(find.text(en.settingsGuestMode), findsOneWidget);

    auth.closes = true;
    await tap(tester, signIn);
    expect(find.text(en.settingsGoogleSignInError), findsNothing);
    expect(signIn, findsOneWidget);

    auth.closes = false;
    await tap(tester, signIn);
    expect(find.text('reader@example.com'), findsOneWidget);
    expect(find.text(en.settingsGoogleAccount), findsOneWidget);
    expect(signIn, findsNothing);

    await tap(tester, find.text(en.settingsGoogleSignOut));
    expect(auth.asked.last, 'out');
    expect(find.text(en.settingsGuestMode), findsOneWidget);
    expect(signIn, findsOneWidget);
  });

  testWidgets('a failed Google sign-in is said in Arabic', (tester) async {
    final ar = lookupAppLocalizations(const Locale('ar'));
    final auth = await open(tester, language: 'ar');
    auth.problem = AccountProblem.other;
    await tap(tester, find.text(ar.settingsGoogleSignIn));
    expect(find.text(ar.settingsGoogleSignInError), findsOneWidget);
    expect(find.text(ar.settingsGuestMode), findsOneWidget);
  });

  testWidgets('email: what is wrong is said, then it signs in', (tester) async {
    final auth = await open(tester);
    await tap(tester, find.byKey(const Key('settings-email-sign-in')));
    final submit = find.byKey(const Key('account-email-submit'));
    final email = find.byKey(const Key('account-email'));
    final password = find.byKey(const Key('account-password'));

    await tap(tester, submit);
    expect(find.text(en.accountBadEmail), findsOneWidget);
    await tester.enterText(email, ' me@example.com ');
    await tap(tester, submit);
    expect(find.text(en.accountPasswordMissing), findsOneWidget);
    expect(auth.asked, isEmpty);

    await tester.enterText(password, 'secret');
    expect(tester.widget<TextField>(password).obscureText, isTrue);
    await tap(tester, find.byKey(const Key('account-password-show')));
    expect(tester.widget<TextField>(password).obscureText, isFalse);

    for (final (problem, text) in [
      (AccountProblem.wrongDetails, en.accountWrongDetails),
      (AccountProblem.offline, en.accountOffline),
      (AccountProblem.tooManyTries, en.accountTooManyTries),
      (AccountProblem.other, en.accountProblem),
    ]) {
      auth.problem = problem;
      await tap(tester, submit);
      expect(find.text(text), findsOneWidget);
    }

    await tap(tester, find.byKey(const Key('account-email-forgot')));
    expect(auth.asked.last, 'reset me@example.com en');
    expect(find.text(en.accountResetSent), findsOneWidget);

    await tap(tester, submit);
    expect(auth.asked.last, 'enter me@example.com secret');
    expect(submit, findsNothing);
    expect(find.text(en.accountEmailAccount), findsOneWidget);
    expect(find.text('me@example.com'), findsOneWidget);
  });

  testWidgets('email: a new account needs a longer password', (tester) async {
    final auth = await open(tester, location: '/settings/account/email');
    await tap(tester, find.byKey(const Key('account-email-switch')));
    await tester.enterText(
      find.byKey(const Key('account-email')),
      'me@example.com',
    );
    final password = find.byKey(const Key('account-password'));
    await tester.enterText(password, '1234567');
    final submit = find.byKey(const Key('account-email-submit'));
    await tap(tester, submit);
    expect(find.text(en.accountWeakPassword), findsOneWidget);
    expect(auth.asked, isEmpty);
    await tester.enterText(password, '12345678');
    auth.problem = AccountProblem.emailTaken;
    await tap(tester, submit);
    expect(find.text(en.accountEmailTaken), findsOneWidget);
  });

  for (final language in ['ar', 'en']) {
    testWidgets('email form fits a small phone with large text, $language', (
      tester,
    ) async {
      await open(
        tester,
        location: '/settings/account/email',
        language: language,
        textScale: 2,
        size: const Size(320, 568),
      );
      await tap(tester, find.byKey(const Key('account-email-switch')));
      await tap(tester, find.byKey(const Key('account-email-submit')));
      expect(tester.takeException(), isNull);
      expect(find.byKey(const Key('account-email-message')), findsOneWidget);
    });
  }

  test('nobody learns which addresses have an account', () {
    for (final code in ['user-not-found', 'wrong-password', 'user-disabled']) {
      expect(
        FirebaseAccountAuth.problemOf(code),
        FirebaseAccountAuth.problemOf('invalid-credential'),
      );
    }
    expect(
      FirebaseAccountAuth.problemOf('network-request-failed'),
      AccountProblem.offline,
    );
    expect(FirebaseAccountAuth.problemOf('new-code'), AccountProblem.other);
  });

  test('only the old sign-in is taken off the phone', () {
    expect(isOldSession('sb-abcdefgh-auth-token'), isTrue);
    expect(isOldSession('supabase.auth.token-code-verifier'), isTrue);
    for (final key in ['account.sync.v1', 'reminders.v1', 'sb-theme']) {
      expect(isOldSession(key), isFalse);
    }
  });
}
