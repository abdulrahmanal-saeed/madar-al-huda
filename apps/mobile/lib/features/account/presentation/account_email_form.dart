import 'dart:async';

import 'package:flutter/services.dart' show TextInput;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/auth/account_auth.dart';
import '../../../core/localization/generated/app_localizations.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/responsive_content.dart';

/// What to tell the user when an account request did not work.
String accountProblemText(AppLocalizations l10n, Object error) =>
    switch (error) {
      AccountException(:final problem) => switch (problem) {
        AccountProblem.wrongDetails => l10n.accountWrongDetails,
        AccountProblem.emailTaken => l10n.accountEmailTaken,
        AccountProblem.badEmail => l10n.accountBadEmail,
        AccountProblem.weakPassword => l10n.accountWeakPassword,
        AccountProblem.offline => l10n.accountOffline,
        AccountProblem.tooManyTries => l10n.accountTooManyTries,
        AccountProblem.other => l10n.accountProblem,
      },
      _ => l10n.accountProblem,
    };

class AccountEmailScreen extends StatelessWidget {
  const AccountEmailScreen({super.key});

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: Text(context.l10n.accountEmailSignIn)),
    body: SafeArea(
      child: ResponsiveContent(
        child: SingleChildScrollView(
          padding: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
          child: AccountEmailForm(onDone: () => Navigator.of(context).pop()),
        ),
      ),
    ),
  );
}

/// Signing in, or making an account, with an email and a password.
class AccountEmailForm extends ConsumerStatefulWidget {
  const AccountEmailForm({required this.onDone, super.key});

  final VoidCallback onDone;

  @override
  ConsumerState<AccountEmailForm> createState() => _AccountEmailFormState();
}

class _AccountEmailFormState extends ConsumerState<AccountEmailForm> {
  static const _shortest = 8;

  final _email = TextEditingController();
  final _password = TextEditingController();
  bool _creating = false;
  bool _hidden = true;
  bool _working = false;
  String? _message;
  bool _wrong = false;

  @override
  void dispose() {
    _email.dispose();
    _password.dispose();
    super.dispose();
  }

  void _say(String message, {bool wrong = true}) {
    if (!mounted) return;
    setState(() {
      _message = message;
      _wrong = wrong;
    });
  }

  /// The address as typed, or null after saying what is wrong with it.
  String? _address() {
    final email = _email.text.trim();
    if (RegExp(r'^[^@\s]+@[^@\s]+\.[^@\s]+$').hasMatch(email)) return email;
    _say(context.l10n.accountBadEmail);
    return null;
  }

  Future<void> _run(Future<void> Function(AccountAuth auth) action) async {
    final auth = ref.read(accountAuthProvider);
    if (_working || auth == null) return;
    final l10n = context.l10n;
    setState(() {
      _working = true;
      _message = null;
    });
    try {
      await action(auth);
    } on Object catch (error) {
      _say(accountProblemText(l10n, error));
    } finally {
      if (mounted) setState(() => _working = false);
    }
  }

  void _submit() {
    final email = _address();
    if (email == null) return;
    final password = _password.text;
    if (password.length < (_creating ? _shortest : 1)) {
      _say(
        _creating
            ? context.l10n.accountWeakPassword
            : context.l10n.accountPasswordMissing,
      );
      return;
    }
    final language = Localizations.localeOf(context).languageCode;
    unawaited(
      _run((auth) async {
        _creating
            ? await auth.createWithEmail(email, password, language: language)
            : await auth.signInWithEmail(email, password);
        TextInput.finishAutofillContext();
        if (mounted) widget.onDone();
      }),
    );
  }

  void _forgot() {
    final email = _address();
    if (email == null) return;
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    unawaited(
      _run((auth) async {
        await auth.sendPasswordReset(email, language: language);
        _say(l10n.accountResetSent, wrong: false);
      }),
    );
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    return AutofillGroup(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          TextField(
            key: const Key('account-email'),
            controller: _email,
            enabled: !_working,
            keyboardType: TextInputType.emailAddress,
            textInputAction: TextInputAction.next,
            textDirection: TextDirection.ltr,
            autocorrect: false,
            autofillHints: const [AutofillHints.email],
            decoration: InputDecoration(labelText: l10n.accountEmail),
          ),
          const SizedBox(height: AppSpacing.lg),
          TextField(
            key: const Key('account-password'),
            controller: _password,
            enabled: !_working,
            obscureText: _hidden,
            enableSuggestions: false,
            autocorrect: false,
            textDirection: TextDirection.ltr,
            textInputAction: TextInputAction.done,
            onSubmitted: (_) => _submit(),
            autofillHints: [
              if (_creating)
                AutofillHints.newPassword
              else
                AutofillHints.password,
            ],
            decoration: InputDecoration(
              labelText: l10n.accountPassword,
              helperText: _creating ? l10n.accountPasswordHint : null,
              suffixIcon: IconButton(
                key: const Key('account-password-show'),
                tooltip: _hidden
                    ? l10n.accountPasswordShow
                    : l10n.accountPasswordHide,
                onPressed: () => setState(() => _hidden = !_hidden),
                icon: Icon(
                  _hidden
                      ? Icons.visibility_outlined
                      : Icons.visibility_off_outlined,
                ),
              ),
            ),
          ),
          if (_message case final message?)
            Padding(
              padding: const EdgeInsets.only(top: AppSpacing.md),
              child: Semantics(
                liveRegion: true,
                child: Text(
                  message,
                  key: const Key('account-email-message'),
                  style: theme.textTheme.bodyMedium?.copyWith(
                    color: _wrong ? colors.error : colors.onSurface,
                    height: 1.6,
                  ),
                ),
              ),
            ),
          const SizedBox(height: AppSpacing.lg),
          FilledButton(
            key: const Key('account-email-submit'),
            style: FilledButton.styleFrom(minimumSize: const Size(0, 52)),
            onPressed: _working ? null : _submit,
            child: Text(
              _creating ? l10n.accountCreate : l10n.accountEnter,
              textAlign: TextAlign.center,
            ),
          ),
          const SizedBox(height: AppSpacing.sm),
          TextButton(
            key: const Key('account-email-switch'),
            onPressed: _working
                ? null
                : () => setState(() {
                    _creating = !_creating;
                    _message = null;
                  }),
            child: Text(
              _creating ? l10n.accountHaveOne : l10n.accountNeedOne,
              textAlign: TextAlign.center,
            ),
          ),
          if (!_creating)
            TextButton(
              key: const Key('account-email-forgot'),
              onPressed: _working ? null : _forgot,
              child: Text(l10n.accountForgot, textAlign: TextAlign.center),
            ),
        ],
      ),
    );
  }
}
