import 'dart:async';

import 'package:firebase_auth/firebase_auth.dart';
import 'package:firebase_core/firebase_core.dart';
import 'package:flutter/foundation.dart';
import 'package:google_sign_in_platform_interface/google_sign_in_platform_interface.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'account_auth.dart';

/// Accounts in Firebase Authentication: Google, or an email and a password.
class FirebaseAccountAuth implements AccountAuth {
  FirebaseAccountAuth(this._auth);

  final FirebaseAuth _auth;
  Future<void>? _googleReady;

  static const _patience = Duration(seconds: 30);

  /// The Firebase project the accounts and what they keep are in.
  String get project => _auth.app.options.projectId;

  static AccountUser? _user(User? user) {
    if (user == null) return null;
    final ways = {for (final way in user.providerData) way.providerId};
    return AccountUser(
      id: user.uid,
      email: user.email,
      name: user.displayName,
      confirmed: user.emailVerified,
      hasPassword:
          ways.contains(EmailAuthProvider.PROVIDER_ID) &&
          !ways.contains(GoogleAuthProvider.PROVIDER_ID),
    );
  }

  @override
  AccountUser? get currentUser => _user(_auth.currentUser);

  @override
  Stream<AccountUser?> get changes =>
      _auth.userChanges().map(_user).distinct().asBroadcastStream();

  Future<T> _try<T>(Future<T> Function() action) async {
    try {
      return await action();
    } on FirebaseAuthException catch (error) {
      throw AccountException(problemOf(error.code));
    } on GoogleSignInException {
      throw const AccountException(AccountProblem.other);
    } on TimeoutException {
      throw const AccountException(AccountProblem.offline);
    }
  }

  @visibleForTesting
  static AccountProblem problemOf(String code) => switch (code) {
    // An address without an account and a wrong password read the same, so
    // nobody can ask which addresses have one.
    'invalid-credential' ||
    'INVALID_LOGIN_CREDENTIALS' ||
    'wrong-password' ||
    'user-not-found' ||
    'user-mismatch' ||
    'user-disabled' => AccountProblem.wrongDetails,
    'email-already-in-use' => AccountProblem.emailTaken,
    'invalid-email' || 'missing-email' => AccountProblem.badEmail,
    'weak-password' ||
    'password-does-not-meet-requirements' => AccountProblem.weakPassword,
    'network-request-failed' => AccountProblem.offline,
    'too-many-requests' || 'quota-exceeded' => AccountProblem.tooManyTries,
    _ => AccountProblem.other,
  };

  /// Google's answer, or null when the user closed its window.
  Future<OAuthCredential?> _google() async {
    final google = GoogleSignInPlatform.instance;
    try {
      await (_googleReady ??= google.init(const InitParameters()));
    } on Object {
      _googleReady = null;
      rethrow;
    }
    try {
      final answer = await google.authenticate(const AuthenticateParameters());
      final idToken = answer.authenticationTokens.idToken;
      if (idToken == null) throw const AccountException(AccountProblem.other);
      return GoogleAuthProvider.credential(idToken: idToken);
    } on GoogleSignInException catch (error) {
      if (error.code == GoogleSignInExceptionCode.canceled) return null;
      rethrow;
    }
  }

  @override
  Future<bool> signInWithGoogle() => _try(() async {
    final credential = await _google();
    if (credential == null) return false;
    await _auth.signInWithCredential(credential).timeout(_patience);
    return true;
  });

  @override
  Future<void> signInWithEmail(String email, String password) => _try(
    () => _auth
        .signInWithEmailAndPassword(email: email, password: password)
        .timeout(_patience),
  );

  @override
  Future<void> createWithEmail(
    String email,
    String password, {
    required String language,
  }) => _try(() async {
    await _auth
        .createUserWithEmailAndPassword(email: email, password: password)
        .timeout(_patience);
    try {
      await sendConfirmation(language: language);
    } on AccountException {
      // The account is there; Settings offers to send the message again.
    }
  });

  @override
  Future<void> sendConfirmation({required String language}) => _try(() async {
    await _auth.setLanguageCode(language);
    await _auth.currentUser?.sendEmailVerification().timeout(_patience);
  });

  @override
  Future<void> sendPasswordReset(String email, {required String language}) =>
      _try(() async {
        await _auth.setLanguageCode(language);
        try {
          await _auth.sendPasswordResetEmail(email: email).timeout(_patience);
        } on FirebaseAuthException catch (error) {
          if (error.code != 'user-not-found') rethrow;
        }
      });

  @override
  Future<void> refresh() => _try(() async {
    await _auth.currentUser?.reload().timeout(_patience);
    // The token still says the address is not confirmed until it is renewed.
    if (_auth.currentUser?.emailVerified ?? false) {
      await _auth.currentUser?.getIdToken(true).timeout(_patience);
    }
  });

  @override
  Future<bool> confirmIdentity({String? password}) => _try(() async {
    final user = _auth.currentUser;
    if (user == null) throw const AccountException(AccountProblem.other);
    final credential = password == null
        ? await _google()
        : EmailAuthProvider.credential(
            email: user.email ?? '',
            password: password,
          );
    if (credential == null) return false;
    await user.reauthenticateWithCredential(credential).timeout(_patience);
    return true;
  });

  @override
  Future<String> token({bool fresh = false}) => _try(() async {
    final token = await _auth.currentUser?.getIdToken(fresh).timeout(_patience);
    return token ?? (throw const AccountException(AccountProblem.other));
  });

  @override
  Future<void> signOut() async {
    await _auth.signOut();
    try {
      // So the next sign-in offers the accounts again.
      await GoogleSignInPlatform.instance.signOut(const SignOutParams());
    } on Object {
      // Not signed in with Google, or its services are missing.
    }
  }

  @override
  Future<void> delete() => _try(() async {
    await _auth.currentUser?.delete().timeout(_patience);
  });
}

/// Null on the website, and in a build without the Firebase values.
Future<FirebaseAccountAuth?> initializeAccounts() async {
  if (kIsWeb || defaultTargetPlatform != TargetPlatform.android) return null;
  unawaited(_forgetOldSessions());
  try {
    await Firebase.initializeApp();
    return FirebaseAccountAuth(FirebaseAuth.instance);
  } on Object {
    // The app still starts, without accounts.
    return null;
  }
}

/// Accounts were kept elsewhere before; the sign-in it left on the phone is
/// of no use any more.
Future<void> _forgetOldSessions() async {
  try {
    final stored = await SharedPreferences.getInstance();
    for (final key in stored.getKeys().where(isOldSession).toList()) {
      await stored.remove(key);
    }
  } on Object {
    // Tried again the next time the app opens.
  }
}

@visibleForTesting
bool isOldSession(String key) =>
    (key.startsWith('sb-') && key.contains('-auth-token')) ||
    key.startsWith('supabase.auth.token');
