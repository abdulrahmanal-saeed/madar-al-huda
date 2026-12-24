import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_router.dart';
import '../../../core/auth/account_auth.dart';
import '../../../core/routing/app_routes.dart';
import '../application/account_sync.dart';

/// Keeps the account copy up to date for those who asked for it: when the app
/// opens, when it is left, and after it was away for a while. Someone who
/// just signed in is asked first, once.
class AccountSyncRunner extends ConsumerStatefulWidget {
  const AccountSyncRunner({required this.child, super.key});

  final Widget child;

  @override
  ConsumerState<AccountSyncRunner> createState() => _AccountSyncRunnerState();
}

class _AccountSyncRunnerState extends ConsumerState<AccountSyncRunner> {
  static const _away = Duration(minutes: 5);

  late final AppLifecycleListener _lifecycle;
  StreamSubscription<AccountUser?>? _signIns;

  /// Whose sign-in was already answered; null for a guest.
  String? _seen;
  DateTime? _left;

  void _sync() => unawaited(ref.read(accountSyncProvider.notifier).syncNow());

  @override
  void initState() {
    super.initState();
    _lifecycle = AppLifecycleListener(
      onHide: () {
        _left = DateTime.now();
        _sync();
      },
      onShow: () {
        final left = _left;
        if (left != null && DateTime.now().difference(left) > _away) _sync();
        _askConfirmed();
      },
    );
    final auth = ref.read(accountAuthProvider);
    _seen = _ready(auth?.currentUser);
    _signIns = auth?.changes.listen(_onAuth, onError: (Object _) {});
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted) _sync();
    });
  }

  /// They may be back from the message that confirms their address.
  void _askConfirmed() {
    final auth = ref.read(accountAuthProvider);
    if (auth?.currentUser?.confirmed ?? true) return;
    unawaited(auth!.refresh().catchError((Object _) {}));
  }

  /// Nothing is asked before the address is confirmed.
  static String? _ready(AccountUser? user) =>
      user != null && user.confirmed ? user.id : null;

  void _onAuth(AccountUser? change) {
    final user = _ready(change);
    final signedIn = user != null && user != _seen;
    _seen = user;
    if (!signedIn || ref.read(syncServerProvider) == null) return;
    if (ref.read(accountSyncProvider).answered(user)) {
      _sync();
    } else {
      unawaited(ref.read(appRouterProvider).push(AppRoutes.accountBackup));
    }
  }

  @override
  void dispose() {
    unawaited(_signIns?.cancel());
    _lifecycle.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => widget.child;
}
