import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/auth/account_auth.dart';
import 'package:madar_al_huda/core/localization/generated/app_localizations.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/sync/sync_shadow.dart';
import 'package:madar_al_huda/features/account/application/account_name.dart';
import 'package:madar_al_huda/features/account/application/account_sync.dart';
import 'package:madar_al_huda/features/account/presentation/account_backup_screen.dart';
import 'package:madar_al_huda/features/quran/data/local_quran_bookmarks.dart';
import 'package:madar_al_huda/features/worship_log/data/worship_log_store.dart';
import 'package:material_ui/material_ui.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../helpers/fake_auth.dart';
import '../../helpers/memory_sync_server.dart';
import '../../helpers/pump_app.dart';

void main() {
  final en = lookupAppLocalizations(const Locale('en'));
  late FakeAuth auth;
  late MemorySyncServer server;
  late InMemoryKeyValueStore kv;
  SyncShadow? shadow;

  setUp(() {
    auth = FakeAuth();
    server = MemorySyncServer();
    kv = InMemoryKeyValueStore({
      LocalQuranBookmarks.key:
          '[{"id":"h:1:1","edition":"h","surah":1,"ayah":1,'
          '"created":"2026-12-01T00:00:00.000Z","note":null}]',
    });
  });

  Future<void> open(
    WidgetTester tester, {
    String location = AppRoutes.settings,
    WorshipLogStore? log,
    Size size = const Size(412, 3200),
    List<Locale> locales = const [Locale('en')],
    double textScale = 1,
  }) async {
    final (folder, store) = (await tester.runAsync(() async {
      sqfliteFfiInit();
      final folder = await Directory.systemTemp.createTemp('account');
      return (
        folder,
        await SyncShadow.open(
          databaseFactoryFfiNoIsolate,
          '${folder.path}/sync.db',
        ),
      );
    }))!;
    shadow = store;
    addTearDown(
      () => tester.runAsync(() async {
        await auth.events.close();
        await store.close();
        await folder.delete(recursive: true);
      }),
    );
    tester.platformDispatcher.textScaleFactorTestValue = textScale;
    addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
    await pumpMadarApp(
      tester,
      store: kv,
      size: size,
      deviceLocales: locales,
      initialLocation: location,
      worshipLog: log,
      additionalOverrides: [
        accountAuthProvider.overrideWithValue(auth),
        syncServerProvider.overrideWithValue(server),
        syncShadowProvider.overrideWith((_) => store),
      ],
    );
  }

  Future<void> settle(WidgetTester tester) async {
    for (var i = 0; i < 3; i++) {
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 60)),
      );
      await tester.pumpAndSettle();
    }
  }

  testWidgets('signing in asks first; declining uploads nothing', (
    tester,
  ) async {
    await open(tester);
    auth.returnFromGoogle();
    await settle(tester);
    expect(find.byType(AccountBackupScreen), findsOneWidget);
    expect(find.text(en.accountBackupProtection), findsOneWidget);
    expect(server.rows, isEmpty);
    await tester.tap(find.byKey(const Key('backup-later')));
    await settle(tester);
    expect(server.rows, isEmpty);
    expect(find.byKey(const Key('account-backup-off')), findsOneWidget);
    // Not asked again on the next sign-in.
    auth.become(null);
    await settle(tester);
    auth.returnFromGoogle();
    await settle(tester);
    expect(find.byType(AccountBackupScreen), findsNothing);
    expect(server.rows, isEmpty);
  });

  testWidgets('agreeing keeps the progress and the name', (tester) async {
    await open(tester);
    auth.returnFromGoogle();
    await settle(tester);
    await tester.tap(find.byKey(const Key('backup-agree')));
    await settle(tester);
    expect(
      server.rows.keys.map((key) => key.kind).toSet(),
      containsAll(['bookmark', 'profile']),
    );
    expect(kv.getString(AccountName.key), 'عبد الله محمود');
    expect(find.byKey(const Key('account-backup-on')), findsOneWidget);
    expect(find.textContaining('Last saved'), findsOneWidget);

    // The name can be changed, and the change is kept too.
    await tester.tap(find.byKey(const Key('account-name')));
    await tester.pumpAndSettle();
    await tester.enterText(
      find.byKey(const Key('account-name-field')),
      '  Abdullah  ',
    );
    await tester.tap(find.text(en.accountNameSave));
    await settle(tester);
    expect(server.rows[(kind: 'profile', item: 'name')]!.data, 'Abdullah');

    server.offline = true;
    await tester.tap(find.byKey(const Key('account-sync-now')));
    await settle(tester);
    expect(find.text(en.accountSyncFailed), findsOneWidget);

    await tester.tap(find.byKey(const Key('account-backup-stop')));
    await settle(tester);
    expect(find.byKey(const Key('account-backup-off')), findsOneWidget);
    expect(server.rows, isNotEmpty);
  });

  testWidgets('someone signed in before this version uploads nothing', (
    tester,
  ) async {
    auth.currentUser = const AccountUser(id: 'me');
    await open(tester);
    await settle(tester);
    expect(server.rows, isEmpty);
    await tester.tap(find.byKey(const Key('account-backup-off')));
    await tester.pumpAndSettle();
    expect(find.byType(AccountBackupScreen), findsOneWidget);
  });

  testWidgets('another account on this phone is told before joining', (
    tester,
  ) async {
    await open(tester);
    await tester.runAsync(
      () => shadow!.save(const {}, meta: {'owner': 'someone'}),
    );
    auth.returnFromGoogle();
    await settle(tester);
    expect(find.byKey(const Key('backup-other-account')), findsOneWidget);
    expect(server.rows, isEmpty);
  });

  testWidgets('an account from before the move is not someone else', (
    tester,
  ) async {
    const old = '7c0f4a52-91d3-4e0b-8c55-2f6f3f0a1b9d';
    await kv.setString(AccountName.key, 'Chosen');
    await kv.setString(
      AccountSyncController.key,
      '{"user":"$old","on":true,"excuse":false}',
    );
    await open(tester);
    await tester.runAsync(() => shadow!.save(const {}, meta: {'owner': old}));
    auth.returnFromGoogle();
    await settle(tester);
    // Asked again, because this copy is kept in another place.
    expect(find.byType(AccountBackupScreen), findsOneWidget);
    expect(find.byKey(const Key('backup-other-account')), findsNothing);
    expect(server.rows, isEmpty);
    await tester.tap(find.byKey(const Key('backup-agree')));
    await settle(tester);
    expect(server.rows, isNotEmpty);
    expect(kv.getString(AccountName.key), 'Chosen');
  });

  testWidgets('deleting the account asks, then leaves the phone as it was', (
    tester,
  ) async {
    await open(tester);
    auth.returnFromGoogle();
    await settle(tester);
    await tester.tap(find.byKey(const Key('backup-agree')));
    await settle(tester);

    final delete = find.byKey(const ValueKey('delete-account'));
    await tester.tap(delete);
    await tester.pumpAndSettle();
    await tester.tap(find.text(en.accountCancel));
    await settle(tester);
    expect(server.deleted, isFalse);

    server.offline = true;
    await tester.tap(delete);
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('account-delete-confirm')));
    await settle(tester);
    expect(find.text(en.accountDeleteFailed), findsOneWidget);
    expect(auth.currentUser, isNotNull);
    // Nothing more goes to an account that is being deleted.
    expect(find.byKey(const Key('account-backup-off')), findsOneWidget);

    server.offline = false;
    await tester.pump(const Duration(seconds: 6));
    await tester.pumpAndSettle();
    await tester.tap(delete);
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('account-delete-confirm')));
    await settle(tester);
    expect(server.deleted, isTrue);
    expect(server.rows, isEmpty);
    expect(auth.currentUser, isNull);
    expect(find.text(en.settingsGuestMode), findsOneWidget);
    expect(kv.getString(LocalQuranBookmarks.key), contains('h:1:1'));
  });

  testWidgets('nothing is kept before the address is confirmed', (
    tester,
  ) async {
    await open(tester);
    await auth.createWithEmail('me@example.com', 'password', language: 'en');
    await settle(tester);
    expect(find.byType(AccountBackupScreen), findsNothing);
    expect(find.byKey(const Key('account-backup-off')), findsNothing);
    expect(find.text(en.accountConfirmTitle), findsOneWidget);

    await tester.tap(find.byKey(const Key('account-confirm-done')));
    await settle(tester);
    expect(find.text(en.accountNotConfirmed), findsOneWidget);
    await tester.tap(find.byKey(const Key('account-confirm-again')));
    await settle(tester);
    expect(auth.asked.last, 'confirm en');
    expect(server.rows, isEmpty);

    await tester.pump(const Duration(seconds: 6));
    await tester.pumpAndSettle();
    // Coming back from the message is enough.
    auth.opened = true;
    for (final state in [
      AppLifecycleState.inactive,
      AppLifecycleState.hidden,
      AppLifecycleState.inactive,
      AppLifecycleState.resumed,
    ]) {
      tester.binding.handleAppLifecycleStateChanged(state);
    }
    await settle(tester);
    expect(find.byType(AccountBackupScreen), findsOneWidget);
    await tester.tap(find.byKey(const Key('backup-agree')));
    await settle(tester);
    expect(server.rows, isNotEmpty);
    expect(find.text(en.accountConfirmTitle), findsNothing);
  });

  testWidgets('an email account is deleted only with its password', (
    tester,
  ) async {
    await open(tester);
    await auth.signInWithEmail('me@example.com', 'password');
    await settle(tester);
    await tester.tap(find.byKey(const Key('backup-agree')));
    await settle(tester);
    final delete = find.byKey(const ValueKey('delete-account'));
    final sure = find.byKey(const Key('account-delete-confirm'));
    await tester.tap(delete);
    await tester.pumpAndSettle();
    expect(tester.widget<FilledButton>(sure).onPressed, isNull);
    await tester.enterText(
      find.byKey(const Key('account-delete-password')),
      'wrong',
    );
    await tester.pump();
    auth.problem = AccountProblem.wrongDetails;
    await tester.tap(sure);
    await settle(tester);
    expect(find.text(en.accountWrongDetails), findsOneWidget);
    expect(server.deleted, isFalse);
    expect(server.rows, isNotEmpty);

    await tester.pump(const Duration(seconds: 6));
    await tester.pumpAndSettle();
    await tester.tap(delete);
    await tester.pumpAndSettle();
    await tester.enterText(
      find.byKey(const Key('account-delete-password')),
      'password',
    );
    await tester.pump();
    await tester.tap(sure);
    await settle(tester);
    expect(auth.asked, contains('identity password'));
    expect(server.deleted, isTrue);
    expect(auth.currentUser, isNull);
  });

  testWidgets('closing Google’s window keeps the account', (tester) async {
    await open(tester);
    auth.returnFromGoogle();
    await settle(tester);
    await tester.tap(find.byKey(const Key('backup-agree')));
    await settle(tester);
    auth.closes = true;
    await tester.tap(find.byKey(const ValueKey('delete-account')));
    await tester.pumpAndSettle();
    expect(find.text(en.accountDeleteGoogle), findsOneWidget);
    await tester.tap(find.byKey(const Key('account-delete-confirm')));
    await settle(tester);
    expect(server.deleted, isFalse);
    expect(find.text(en.accountDeleteFailed), findsNothing);
    expect(find.byKey(const Key('account-backup-on')), findsOneWidget);
  });

  testWidgets('the greeting uses the first name', (tester) async {
    await kv.setString(AccountName.key, 'عبد الله محمود');
    await open(tester, location: AppRoutes.home, size: phoneSize);
    expect(find.text(en.homeGreetingName('عبد\u00A0الله')), findsOneWidget);
  });

  testWidgets('the invitation is closed once for good', (tester) async {
    final log = (await tester.runAsync(() async {
      sqfliteFfiInit();
      return WorshipLogStore.open(
        databaseFactoryFfiNoIsolate,
        inMemoryDatabasePath,
      );
    }))!;
    addTearDown(() => tester.runAsync(log.close));
    await open(tester, location: AppRoutes.progress, log: log);
    await settle(tester);
    expect(find.byKey(const Key('account-invite')), findsOneWidget);
    await tester.tap(find.byKey(const Key('account-invite-close')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('account-invite')), findsNothing);
    expect(kv.getBool('account.inviteClosed.v1'), isTrue);
  });

  for (final language in ['ar', 'en']) {
    testWidgets('the consent page fits a small screen with large text '
        '($language)', (tester) async {
      await open(
        tester,
        location: AppRoutes.accountBackup,
        size: const Size(320, 640),
        locales: [Locale(language)],
        textScale: 2,
      );
      expect(tester.takeException(), isNull);
      expect(find.byKey(const Key('backup-agree')), findsOneWidget);
    });
  }
}
