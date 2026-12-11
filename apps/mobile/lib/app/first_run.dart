import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../core/auth/google_account.dart';
import '../core/localization/l10n_extension.dart';
import '../core/platform/web_app.dart';
import '../core/storage/key_value_store.dart';
import '../core/storage/storage_providers.dart';
import '../core/theme/app_tokens.dart';
import '../core/widgets/madar_media.dart';
import '../features/reminders/application/reminder_settings_controller.dart';
import '../features/reminders/data/reminder_scheduler.dart';
import '../features/reminders/domain/reminder_settings.dart';
import '../features/reminders/presentation/reminder_settings_sections.dart';
import '../features/settings/application/settings_controller.dart';
import '../features/settings/domain/app_settings.dart';
import '../features/worship/application/worship_location.dart';
import 'first_run_account.dart';

/// Set once the first-run steps are finished or skipped.
const firstRunDoneKey = 'app.firstRunDone.v1';

/// Whether the first-run steps are done. A store that cannot answer never
/// blocks the app: it opens normally.
bool firstRunDone(KeyValueStore store) {
  try {
    return store.getBool(firstRunDoneKey) ?? false;
  } on Object {
    return true;
  }
}

/// The first launch: account, language and theme, location, and notifications.
class FirstRunFlow extends ConsumerStatefulWidget {
  const FirstRunFlow({required this.onDone, super.key});

  final VoidCallback onDone;

  @override
  ConsumerState<FirstRunFlow> createState() => _FirstRunFlowState();
}

enum _Step { account, look, location, notifications }

/// Every on/off reminder, for the first-run «select all» button.
typedef _ReminderSwitch = ({
  bool Function(ReminderSettings s) value,
  ReminderSettings Function(ReminderSettings s, bool on) apply,
});

final List<_ReminderSwitch> _reminders = [
  (value: (s) => s.adhan, apply: (s, on) => s.copyWith(adhan: on)),
  (
    value: (s) => s.beforePrayer,
    apply: (s, on) => s.copyWith(beforePrayer: on),
  ),
  (value: (s) => s.beforeIqama, apply: (s, on) => s.copyWith(beforeIqama: on)),
  (
    value: (s) => s.prayerStatus,
    apply: (s, on) => s.copyWith(prayerStatus: on),
  ),
  (value: (s) => s.morning, apply: (s, on) => s.copyWith(morning: on)),
  (value: (s) => s.evening, apply: (s, on) => s.copyWith(evening: on)),
  (value: (s) => s.afterPrayer, apply: (s, on) => s.copyWith(afterPrayer: on)),
  (value: (s) => s.bedtime, apply: (s, on) => s.copyWith(bedtime: on)),
  (value: (s) => s.kahf, apply: (s, on) => s.copyWith(kahf: on)),
  (value: (s) => s.suhoor, apply: (s, on) => s.copyWith(suhoor: on)),
  (value: (s) => s.iftar, apply: (s, on) => s.copyWith(iftar: on)),
  (value: (s) => s.fastMonThu, apply: (s, on) => s.copyWith(fastMonThu: on)),
  (
    value: (s) => s.fastWhiteDays,
    apply: (s, on) => s.copyWith(fastWhiteDays: on),
  ),
  (
    value: (s) => s.fastOccasions,
    apply: (s, on) => s.copyWith(fastOccasions: on),
  ),
  (value: (s) => s.dailyDua, apply: (s, on) => s.copyWith(dailyDua: on)),
  (value: (s) => s.hadithOfDay, apply: (s, on) => s.copyWith(hadithOfDay: on)),
  (value: (s) => s.wird, apply: (s, on) => s.copyWith(wird: on)),
  (value: (s) => s.ayahOfDay, apply: (s, on) => s.copyWith(ayahOfDay: on)),
  (value: (s) => s.review, apply: (s, on) => s.copyWith(review: on)),
  (value: (s) => s.streak, apply: (s, on) => s.copyWith(streak: on)),
  (value: (s) => s.friday, apply: (s, on) => s.copyWith(friday: on)),
  (value: (s) => s.qiyam, apply: (s, on) => s.copyWith(qiyam: on)),
  (value: (s) => s.duha, apply: (s, on) => s.copyWith(duha: on)),
  (value: (s) => s.seasons, apply: (s, on) => s.copyWith(seasons: on)),
];

class _FirstRunFlowState extends ConsumerState<FirstRunFlow> {
  late _Step _step =
      phoneOnlyFeatures && ref.read(googleAuthProvider)?.currentUser == null
      ? _Step.account
      : _Step.look;
  bool _busy = false;
  late ReminderSettings _choice = ref.read(reminderSettingsProvider);

  /// The website skips mobile account setup and background notifications.
  static final _steps = phoneOnlyFeatures
      ? _Step.values
      : const [_Step.look, _Step.location];

  void _continueFromAccount() {
    // The Google callback can arrive while the guest transition is settling.
    if (_step == _Step.account) _next();
  }

  void _next() {
    final at = _steps.indexOf(_step);
    if (at == _steps.length - 1) {
      unawaited(_finish());
      return;
    }
    setState(() => _step = _steps[at + 1]);
  }

  Future<void> _run(Future<void> Function() action) async {
    if (_busy) return;
    setState(() => _busy = true);
    try {
      await action();
    } on Object {
      // A refused or failed request never blocks the first run.
    }
    if (!mounted) return;
    setState(() => _busy = false);
    _next();
  }

  Future<void> _finish() async {
    if (_busy) return;
    setState(() => _busy = true);
    final choice = _choice;
    try {
      await ref.read(reminderSettingsProvider.notifier).update(choice);
      if (choice.anyEnabled && phoneOnlyFeatures) {
        final scheduler = ref.read(reminderSchedulerProvider);
        if (!(await scheduler.permissions()).notifications) {
          await scheduler.requestNotifications();
        }
      }
    } on Object {
      // Reminders stay editable from Settings if saving fails here.
    }
    try {
      await ref
          .read(keyValueStoreProvider)
          .setBool(firstRunDoneKey, value: true);
    } on Object {
      // Shown again next launch if the flag could not be saved.
    }
    if (mounted) widget.onDone();
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final page = switch (_step) {
      _Step.account => FirstRunAccount(
        key: const Key('first-run-account'),
        onContinue: _continueFromAccount,
      ),
      _Step.look => _look(context),
      _Step.location => _location(context),
      _Step.notifications => _notifications(context),
    };
    return Material(
      color: scheme.surface,
      child: SafeArea(
        child: Column(
          children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(
                AppSpacing.lg,
                AppSpacing.md,
                AppSpacing.lg,
                0,
              ),
              child: Row(
                children: [
                  for (final step in _steps)
                    Expanded(
                      child: AnimatedContainer(
                        duration: const Duration(milliseconds: 200),
                        height: 4,
                        margin: const EdgeInsets.symmetric(horizontal: 3),
                        decoration: BoxDecoration(
                          color: _steps.indexOf(step) <= _steps.indexOf(_step)
                              ? scheme.primary
                              : scheme.outlineVariant,
                          borderRadius: AppRadii.xlAll,
                        ),
                      ),
                    ),
                ],
              ),
            ),
            Expanded(
              child: AnimatedSwitcher(
                duration: const Duration(milliseconds: 220),
                child: KeyedSubtree(key: ValueKey(_step), child: page),
              ),
            ),
          ],
        ),
      ),
    );
  }

  Widget _heading(BuildContext context, String title) => Text(
    title,
    style: Theme.of(context).textTheme.headlineSmall?.copyWith(
      fontSize: 22,
      fontWeight: FontWeight.w700,
    ),
  );

  Widget _look(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final settings = ref.watch(settingsControllerProvider);
    final controller = ref.read(settingsControllerProvider.notifier);
    final kicker = theme.textTheme.labelMedium?.copyWith(
      fontSize: 12,
      fontWeight: FontWeight.w600,
      color: theme.colorScheme.onSurfaceVariant,
    );
    final arabic =
        settings.language == AppLanguage.arabic ||
        (settings.language == AppLanguage.system &&
            Localizations.localeOf(context).languageCode == 'ar');
    Widget option({
      required Key key,
      required String label,
      required IconData icon,
      required bool selected,
      required VoidCallback onTap,
    }) => Expanded(
      child: Card(
        key: key,
        clipBehavior: Clip.antiAlias,
        color: selected ? theme.colorScheme.primaryContainer : null,
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(18),
          side: BorderSide(
            color: selected
                ? theme.colorScheme.primary
                : theme.colorScheme.outlineVariant,
            width: selected ? 2 : 1,
          ),
        ),
        child: InkWell(
          onTap: onTap,
          child: Padding(
            padding: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
            child: Column(
              children: [
                Icon(icon),
                const SizedBox(height: AppSpacing.sm),
                Text(label, style: theme.textTheme.titleMedium),
              ],
            ),
          ),
        ),
      ),
    );
    Widget segment({
      required Key key,
      required String label,
      required bool selected,
      required VoidCallback onTap,
    }) => Expanded(
      child: Material(
        color: selected
            ? theme.colorScheme.surfaceContainerLow
            : Colors.transparent,
        elevation: selected ? 1 : 0,
        shadowColor: const Color(0x1F000000),
        borderRadius: BorderRadius.circular(9),
        child: InkWell(
          key: key,
          borderRadius: BorderRadius.circular(9),
          onTap: onTap,
          child: Padding(
            padding: const EdgeInsets.symmetric(vertical: 10),
            child: Text(
              label,
              textAlign: TextAlign.center,
              style: TextStyle(
                fontSize: 13,
                fontWeight: selected ? FontWeight.w600 : FontWeight.w500,
              ),
            ),
          ),
        ),
      ),
    );
    final dark =
        settings.theme == AppThemePreference.dark ||
        (settings.theme == AppThemePreference.system &&
            MediaQuery.platformBrightnessOf(context) == Brightness.dark);
    return _Page(
      action: FilledButton(
        key: const Key('first-run-next'),
        onPressed: _next,
        child: Text(l10n.firstRunNext),
      ),
      children: [
        _heading(context, l10n.firstRunLookTitle),
        const SizedBox(height: AppSpacing.xl),
        Text(l10n.settingsLanguage, style: kicker),
        const SizedBox(height: AppSpacing.sm),
        // The board's segmented control for the language.
        DecoratedBox(
          decoration: BoxDecoration(
            color: theme.colorScheme.surfaceContainer,
            borderRadius: BorderRadius.circular(12),
          ),
          child: Padding(
            padding: const EdgeInsets.all(4),
            child: Row(
              children: [
                segment(
                  key: const Key('first-run-arabic'),
                  label: l10n.languageArabic,
                  selected: arabic,
                  onTap: () => controller.setLanguage(AppLanguage.arabic),
                ),
                segment(
                  key: const Key('first-run-english'),
                  label: l10n.languageEnglish,
                  selected: !arabic,
                  onTap: () => controller.setLanguage(AppLanguage.english),
                ),
              ],
            ),
          ),
        ),
        const SizedBox(height: AppSpacing.lg),
        Text(l10n.settingsAppearance, style: kicker),
        const SizedBox(height: AppSpacing.sm),
        Row(
          children: [
            option(
              key: const Key('first-run-light'),
              label: l10n.themeLight,
              icon: Icons.light_mode_outlined,
              selected: !dark,
              onTap: () => controller.setTheme(AppThemePreference.light),
            ),
            option(
              key: const Key('first-run-dark'),
              label: l10n.themeDark,
              icon: Icons.dark_mode_outlined,
              selected: dark,
              onTap: () => controller.setTheme(AppThemePreference.dark),
            ),
          ],
        ),
      ],
    );
  }

  Widget _location(BuildContext context) {
    final l10n = context.l10n;
    return _Page(
      key: const Key('first-run-location'),
      action: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          FilledButton(
            key: const Key('first-run-allow'),
            onPressed: _busy
                ? null
                : () => _run(
                    () =>
                        ref.read(worshipLocationProvider.notifier).useDevice(),
                  ),
            child: Text(l10n.useLocation),
          ),
          const SizedBox(height: AppSpacing.sm),
          TextButton(
            key: const Key('first-run-later'),
            onPressed: _busy
                ? null
                : () => _run(
                    () => ref
                        .read(worshipLocationProvider.notifier)
                        .deferDeviceAtStartup(),
                  ),
            child: Text(l10n.startupLocationLater),
          ),
        ],
      ),
      children: [
        const SizedBox(height: AppSpacing.lg),
        const LocationHero(),
        const SizedBox(height: AppSpacing.lg),
        Text(
          l10n.startupLocationTitle,
          textAlign: TextAlign.center,
          style: Theme.of(context).textTheme.headlineSmall,
        ),
        const SizedBox(height: AppSpacing.lg),
        Text(
          l10n.firstRunLocationBody,
          textAlign: TextAlign.center,
          style: Theme.of(context).textTheme.bodyLarge?.copyWith(height: 1.7),
        ),
      ],
    );
  }

  Widget _notifications(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final all = _reminders.every((r) => r.value(_choice));
    return _Page(
      key: const Key('first-run-notifications'),
      action: FilledButton(
        key: const Key('first-run-finish'),
        onPressed: _busy ? null : _next,
        child: Text(
          _choice.anyEnabled
              ? l10n.firstRunNotificationsAllow
              : l10n.firstRunStart,
          textAlign: TextAlign.center,
        ),
      ),
      children: [
        _heading(context, l10n.firstRunNotificationsTitle),
        const SizedBox(height: AppSpacing.sm),
        Text(
          l10n.firstRunNotificationsBody,
          style: theme.textTheme.bodyMedium?.copyWith(
            color: theme.colorScheme.onSurfaceVariant,
          ),
        ),
        const SizedBox(height: AppSpacing.md),
        Align(
          alignment: AlignmentDirectional.centerEnd,
          child: OutlinedButton.icon(
            key: const Key('first-run-select-all'),
            onPressed: _busy
                ? null
                : () => setState(() {
                    for (final reminder in _reminders) {
                      _choice = reminder.apply(_choice, !all);
                    }
                  }),
            icon: Icon(all ? Icons.remove_done : Icons.done_all),
            label: Text(all ? l10n.firstRunClearAll : l10n.firstRunSelectAll),
          ),
        ),
        IgnorePointer(
          ignoring: _busy,
          child: ReminderSettingsSections(
            settings: _choice,
            onChanged: (next) async {
              if (!_busy) setState(() => _choice = next);
            },
          ),
        ),
      ],
    );
  }
}

class _Page extends StatelessWidget {
  const _Page({required this.children, required this.action, super.key});

  final List<Widget> children;
  final Widget action;

  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      Expanded(
        child: ListView(
          padding: const EdgeInsets.all(AppSpacing.gutter),
          children: children,
        ),
      ),
      Padding(
        padding: const EdgeInsets.fromLTRB(
          AppSpacing.gutter,
          0,
          AppSpacing.gutter,
          AppSpacing.lg,
        ),
        child: action,
      ),
    ],
  );
}

/// Shows [FirstRunFlow] above the app until it is finished once.
class FirstRunGate extends ConsumerStatefulWidget {
  const FirstRunGate({required this.child, super.key});

  final Widget child;

  @override
  ConsumerState<FirstRunGate> createState() => _FirstRunGateState();
}

class _FirstRunGateState extends ConsumerState<FirstRunGate> {
  late bool _show = !firstRunDone(ref.read(keyValueStoreProvider));

  @override
  Widget build(BuildContext context) => Stack(
    fit: StackFit.expand,
    children: [
      ExcludeSemantics(
        excluding: _show,
        child: IgnorePointer(ignoring: _show, child: widget.child),
      ),
      if (_show)
        // Its own overlay, since this sits above the app's navigator.
        Overlay(
          initialEntries: [
            OverlayEntry(
              builder: (_) =>
                  FirstRunFlow(onDone: () => setState(() => _show = false)),
            ),
          ],
        ),
    ],
  );
}
