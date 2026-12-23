import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:supabase_flutter/supabase_flutter.dart';

/// Google sign-in without Google.
class FakeAuth extends Fake implements GoTrueClient {
  final events = StreamController<AuthState>.broadcast();
  @override
  User? currentUser;

  @override
  Stream<AuthState> get onAuthStateChange => events.stream;

  void returnFromGoogle([String id = 'me']) {
    final user = currentUser = User(
      id: id,
      appMetadata: const {'provider': 'google'},
      userMetadata: const {'full_name': 'عبد الله محمود'},
      aud: 'authenticated',
      email: 'reader@example.com',
      createdAt: '2026-12-01T00:00:00Z',
    );
    events.add(
      AuthState(
        AuthChangeEvent.signedIn,
        Session(accessToken: 'test', tokenType: 'bearer', user: user),
      ),
    );
  }

  @override
  Future<void> signOut({SignOutScope scope = SignOutScope.local}) async {
    currentUser = null;
    events.add(const AuthState(AuthChangeEvent.signedOut, null));
  }
}
