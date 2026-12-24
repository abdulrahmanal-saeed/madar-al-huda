/// Who is signed in, whatever service keeps the accounts. The app never needs
/// an account: a build without one gives null and stays in guest mode.
library;

import 'package:flutter/foundation.dart' show immutable;
import 'package:flutter_riverpod/flutter_riverpod.dart';

@immutable
class AccountUser {
  const AccountUser({
    required this.id,
    this.email,
    this.name,
    this.confirmed = true,
    this.hasPassword = false,
  });

  final String id;
  final String? email;

  /// The name Google gave, if any.
  final String? name;

  /// The email address is known to be theirs. Nothing is kept in an account
  /// before that.
  final bool confirmed;

  /// They sign in with a password rather than with Google.
  final bool hasPassword;

  @override
  bool operator ==(Object other) =>
      other is AccountUser &&
      other.id == id &&
      other.email == email &&
      other.name == name &&
      other.confirmed == confirmed &&
      other.hasPassword == hasPassword;

  @override
  int get hashCode => Object.hash(id, email, name, confirmed, hasPassword);
}

/// Why signing in did not work, as far as the user can do something about it.
enum AccountProblem {
  wrongDetails,
  emailTaken,
  badEmail,
  weakPassword,
  offline,
  tooManyTries,
  other,
}

class AccountException implements Exception {
  const AccountException(this.problem);

  final AccountProblem problem;

  @override
  String toString() => 'AccountException(${problem.name})';
}

/// Everything but [signOut] throws [AccountException] when it fails.
abstract interface class AccountAuth {
  AccountUser? get currentUser;

  /// Who is signed in, each time that changes.
  Stream<AccountUser?> get changes;

  /// Returns false when the user closed Google's window.
  Future<bool> signInWithGoogle();

  Future<void> signInWithEmail(String email, String password);

  /// Makes the account and sends the message that confirms the address.
  Future<void> createWithEmail(
    String email,
    String password, {
    required String language,
  });

  Future<void> sendConfirmation({required String language});

  /// Sends the message that sets a new password. Says nothing about whether
  /// the address has an account.
  Future<void> sendPasswordReset(String email, {required String language});

  /// Asks the service again, for example after the address was confirmed.
  Future<void> refresh();

  /// Proves it is still them, before the account is deleted. [password] is
  /// for an account that has one. Returns false when they closed the window.
  Future<bool> confirmIdentity({String? password});

  /// What shows the service who is asking.
  Future<String> token({bool fresh = false});

  Future<void> signOut();

  /// Deletes the account itself, not what is kept in it.
  Future<void> delete();
}

final accountAuthProvider = Provider<AccountAuth?>((ref) => null);

final accountUserProvider = StreamProvider.autoDispose<AccountUser?>(
  (ref) => ref.watch(accountAuthProvider)?.changes ?? const Stream.empty(),
);

/// Who is signed in now, or null for a guest.
final signedInUserProvider = Provider.autoDispose<AccountUser?>((ref) {
  final session = ref.watch(accountUserProvider);
  return session.hasValue
      ? session.value
      : ref.watch(accountAuthProvider)?.currentUser;
});
