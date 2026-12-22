import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';
import 'package:supabase_flutter/supabase_flutter.dart';

import '../../../app/app_router.dart';
import '../../../core/auth/google_account.dart';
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
  StreamSubscription<AuthState>? _signIns;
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
      },
    );
    _signIns = ref
        .read(googleAuthProvider)
        ?.onAuthStateChange
        .listen(_onAuth, onError: (Object _) {});
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted) _sync();
    });
  }

  void _onAuth(AuthState change) {
    final user = change.session?.user;
    if (change.event != AuthChangeEvent.signedIn || user == null) return;
    if (ref.read(syncServerProvider) == null) return;
    if (ref.read(accountSyncProvider).answered(user.id)) {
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
