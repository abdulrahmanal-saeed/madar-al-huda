import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/auth/account_auth.dart';

/// Accounts without Firebase or Google. What was asked of it is in [asked].
class FakeAuth extends Fake implements AccountAuth {
  FakeAuth([this.currentUser]);

  final events = StreamController<AccountUser?>.broadcast();
  final asked = <String>[];

  /// The next request fails with this, once.
  AccountProblem? problem;

  /// The user closes Google's window.
  bool closes = false;

  /// Whether they have opened the link that confirms the address.
  bool opened = false;

  @override
  AccountUser? currentUser;

  @override
  Stream<AccountUser?> get changes => events.stream;

  void become(AccountUser? user) => events.add(currentUser = user);

  void _ask(String what) {
    asked.add(what);
    if (problem case final failed?) {
      problem = null;
      throw AccountException(failed);
    }
  }

  void returnFromGoogle([String id = 'me']) => become(
    AccountUser(id: id, email: 'reader@example.com', name: 'عبد الله محمود'),
  );

  @override
  Future<bool> signInWithGoogle() async {
    _ask('google');
    if (closes) return false;
    returnFromGoogle();
    return true;
  }

  @override
  Future<void> signInWithEmail(String email, String password) async {
    _ask('enter $email $password');
    become(AccountUser(id: 'mail', email: email, hasPassword: true));
  }

  @override
  Future<void> createWithEmail(
    String email,
    String password, {
    required String language,
  }) async {
    _ask('create $email $password $language');
    become(
      AccountUser(
        id: 'mail',
        email: email,
        hasPassword: true,
        confirmed: false,
      ),
    );
  }

  @override
  Future<void> sendConfirmation({required String language}) async =>
      _ask('confirm $language');

  @override
  Future<void> sendPasswordReset(
    String email, {
    required String language,
  }) async => _ask('reset $email $language');

  @override
  Future<void> refresh() async {
    _ask('refresh');
    final user = currentUser;
    if (opened && user != null) {
      become(AccountUser(id: user.id, email: user.email, hasPassword: true));
    }
  }

  @override
  Future<bool> confirmIdentity({String? password}) async {
    _ask('identity ${password ?? 'google'}');
    return !closes;
  }

  @override
  Future<void> signOut() async {
    asked.add('out');
    become(null);
  }
}
