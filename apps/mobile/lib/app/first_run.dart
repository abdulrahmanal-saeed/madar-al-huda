import 'dart:async';
import 'dart:math' as math;

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../core/auth/account_auth.dart';
import '../core/localization/l10n_extension.dart';
import '../core/platform/web_app.dart';
import '../core/storage/key_value_store.dart';
import '../core/storage/storage_providers.dart';
import '../core/theme/app_look.dart';
import '../core/theme/app_tokens.dart';
import '../core/widgets/app_style.dart';
import '../core/widgets/madar_media.dart';
import '../core/widgets/madar_surfaces.dart';
import '../features/reminders/application/reminder_settings_controller.dart';
import '../features/reminders/data/reminder_scheduler.dart';
import '../features/reminders/domain/reminder_settings.dart';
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
      phoneOnlyFeatures && ref.read(accountAuthProvider)?.currentUser == null
      ? _Step.account
      : _Step.look;
  bool _busy = false;
  late final ReminderSettings _saved = ref.read(reminderSettingsProvider);

  /// The design opens on the balanced set unless reminders are already on.
  late ReminderSettings _choice = _startingChoice(_saved);

  void _set(ReminderSettings next) => setState(() => _choice = next);

  void _pick(_Preset preset) => _set(_withPreset(_choice, preset));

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

  /// «Skip for now»: keeps the reminders as they were and asks for nothing.
  void _skipReminders() {
    setState(() => _choice = _saved);
    unawaited(_finish(ask: false));
  }

  Future<void> _finish({bool ask = true}) async {
    if (_busy) return;
    setState(() => _busy = true);
    final choice = _choice;
    try {
      await ref.read(reminderSettingsProvider.notifier).update(choice);
      if (ask && choice.anyEnabled && phoneOnlyFeatures) {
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
    final bars = [
      for (final step in _steps)
        if (step != _Step.account) step,
    ];
    return Material(
      color: scheme.surface,
      child: SafeArea(
        child: Column(
          children: [
            // The welcome screen has no bar; the setup steps count from it.
            if (_step != _Step.account)
              Padding(
                padding: const EdgeInsets.fromLTRB(
                  AppSpacing.lg,
                  AppSpacing.md,
                  AppSpacing.lg,
                  0,
                ),
                child: Row(
                  children: [
                    for (final step in bars)
                      Expanded(
                        child: AnimatedContainer(
                          duration: AppLook.of(context)
                              .time(const Duration(milliseconds: 200)),
                          height: 4,
                          margin: const EdgeInsets.symmetric(horizontal: 3),
                          decoration: BoxDecoration(
                            color: bars.indexOf(step) <= bars.indexOf(_step)
                                ? scheme.primary
                                : scheme.outlineVariant,
                            borderRadius: context.corners(AppRadii.xl),
                          ),
                        ),
                      ),
                  ],
                ),
              ),
            Expanded(
              child: AnimatedSwitcher(
                duration: AppLook.of(context)
                    .time(const Duration(milliseconds: 220)),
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
    style: Theme.of(context).textTheme.headlineSmall
        ?.copyWith(fontSize: 22, fontWeight: FontWeight.w700),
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
          borderRadius: context.corners(18),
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
        _heading(
          context,
          context.word(AppWord.setupTitle, l10n.firstRunLookTitle),
        ),
        const SizedBox(height: AppSpacing.xl),
        Text(l10n.settingsLanguage, style: kicker),
        const SizedBox(height: AppSpacing.sm),
        // The board's segmented control for the language.
        DecoratedBox(
          decoration: BoxDecoration(
            color: theme.colorScheme.surfaceContainer,
            borderRadius: context.corners(12),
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
              selected: !dark && settings.theme != AppThemePreference.black,
              onTap: () => controller.setTheme(AppThemePreference.light),
            ),
            option(
              key: const Key('first-run-dark'),
              label: l10n.themeDark,
              icon: Icons.dark_mode_outlined,
              selected: dark,
              onTap: () => controller.setTheme(AppThemePreference.dark),
            ),
            option(
              key: const Key('first-run-black'),
              label: Localizations.localeOf(context).languageCode == 'ar'
                  ? 'أسود'
                  : 'Black',
              icon: Icons.brightness_1,
              selected: settings.theme == AppThemePreference.black,
              onTap: () => controller.setTheme(AppThemePreference.black),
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
    final arabic = Localizations.localeOf(context).languageCode == 'ar';
    final wird = TimeOfDay(
      hour: _choice.wirdMinutes ~/ 60,
      minute: _choice.wirdMinutes % 60,
    );
    final rows = [
      (
        key: 'first-run-adhan',
        icon: Icons.mosque_outlined,
        category: MadarCategory.now,
        title: arabic ? 'أذان الصلوات الخمس' : 'Adhan for the five prayers',
        subtitle: arabic ? 'مع صوت الأذان' : 'With the adhan sound',
        value: _choice.adhan,
        apply: (bool on) => _choice.copyWith(adhan: on),
      ),
      (
        key: 'first-run-adhkar',
        icon: Icons.wb_twilight_outlined,
        category: MadarCategory.adhkar,
        title: arabic ? 'أذكار الصباح والمساء' : 'Morning and evening adhkar',
        subtitle: arabic
            ? 'بعد الفجر وبعد المغرب'
            : 'After Fajr and after Maghrib',
        value: _choice.morning && _choice.evening,
        apply: (bool on) => _choice.copyWith(morning: on, evening: on),
      ),
      (
        key: 'first-run-wird',
        icon: Icons.menu_book_outlined,
        category: MadarCategory.quran,
        title: arabic ? 'الورد اليومي' : 'Daily wird',
        subtitle: MaterialLocalizations.of(context).formatTimeOfDay(wird),
        value: _choice.wird,
        apply: (bool on) => _choice.copyWith(wird: on),
      ),
      (
        key: 'first-run-night',
        icon: Icons.nights_stay_outlined,
        category: MadarCategory.academy,
        title: arabic ? 'قيام الليل والضحى' : 'Night prayer and Duha',
        subtitle: null,
        value: _choice.qiyam && _choice.duha,
        apply: (bool on) => _choice.copyWith(qiyam: on, duha: on),
      ),
    ];
    final presets = [
      (
        preset: _Preset.light,
        title: arabic ? 'خفيف' : 'Light',
        subtitle: arabic ? 'الأذان فقط' : 'Adhan only',
      ),
      (
        preset: _Preset.balanced,
        title: arabic ? 'متوازن' : 'Balanced',
        subtitle: arabic ? 'الأذان والأذكار والورد' : 'Adhan, adhkar, wird',
      ),
      (
        preset: _Preset.full,
        title: arabic ? 'كامل' : 'Full',
        subtitle: arabic ? 'كل التذكيرات' : 'Every reminder',
      ),
    ];
    final finishLabel = _choice.anyEnabled
        ? l10n.firstRunNotificationsAllow
        : l10n.firstRunStart;
    return _Page(
      key: const Key('first-run-notifications'),
      action: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          FilledButton(
            key: const Key('first-run-finish'),
            style: FilledButton.styleFrom(minimumSize: const Size(0, 52)),
            onPressed: _busy ? null : _next,
            child: Text(finishLabel, textAlign: TextAlign.center),
          ),
          const SizedBox(height: AppSpacing.xs),
          TextButton(
            key: const Key('first-run-skip'),
            onPressed: _busy ? null : _skipReminders,
            child: Text(arabic ? 'تخطَّ الآن' : 'Skip for now'),
          ),
        ],
      ),
      children: [
        const SizedBox(height: AppSpacing.md),
        const Center(child: _RingingBell()),
        const SizedBox(height: AppSpacing.lg),
        Text(
          arabic ? 'ما الذي نذكّرك به؟' : 'What should we remind you of?',
          textAlign: TextAlign.center,
          style: theme.textTheme.headlineSmall?.copyWith(
            fontSize: 22,
            fontWeight: FontWeight.w700,
          ),
        ),
        const SizedBox(height: AppSpacing.xl),
        // Equal heights for the three cards in a scrolling list.
        IntrinsicHeight(
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              for (final (index, item) in presets.indexed) ...[
                if (index > 0) const SizedBox(width: AppSpacing.sm),
                Expanded(
                  child: _PresetCard(
                    key: Key('first-run-preset-${item.preset.name}'),
                    title: item.title,
                    subtitle: item.subtitle,
                    selected: _sameReminders(
                      _choice,
                      _withPreset(_choice, item.preset),
                    ),
                    onTap: _busy ? null : () => _pick(item.preset),
                  ),
                ),
              ],
            ],
          ),
        ),
        const SizedBox(height: AppSpacing.lg),
        MadarCard(
          padding: EdgeInsets.zero,
          child: Column(
            children: [
              for (final row in rows)
                SwitchListTile(
                  key: Key(row.key),
                  secondary: MadarRowIcon(row.icon, category: row.category),
                  title: Text(row.title),
                  subtitle: row.subtitle == null ? null : Text(row.subtitle!),
                  value: row.value,
                  onChanged: _busy ? null : (on) => _set(row.apply(on)),
                ),
            ],
          ),
        ),
        const SizedBox(height: AppSpacing.md),
        Text(
          arabic
              ? 'يمكنك تغيير التذكيرات في أي وقت من الإعدادات.'
              : 'You can change reminders any time in Settings.',
          textAlign: TextAlign.center,
          style: theme.textTheme.bodySmall?.copyWith(
            color: theme.colorScheme.onSurfaceVariant,
          ),
        ),
      ],
    );
  }
}

/// The design's three ready-made reminder sets.
enum _Preset { light, balanced, full }

/// [settings] with only the reminders of [preset] on.
ReminderSettings _withPreset(ReminderSettings settings, _Preset preset) {
  var next = settings;
  for (final reminder in _reminders) {
    next = reminder.apply(next, preset == _Preset.full);
  }
  return switch (preset) {
    _Preset.full => next,
    _Preset.light => next.copyWith(adhan: true),
    _Preset.balanced => next.copyWith(
      adhan: true,
      morning: true,
      evening: true,
      wird: true,
    ),
  };
}

ReminderSettings _startingChoice(ReminderSettings saved) {
  if (_reminders.any((reminder) => reminder.value(saved))) return saved;
  return _withPreset(saved, _Preset.balanced);
}

bool _sameReminders(ReminderSettings a, ReminderSettings b) =>
    _reminders.every((reminder) => reminder.value(a) == reminder.value(b));

/// One of the three preset cards above the reminder switches.
class _PresetCard extends StatelessWidget {
  const _PresetCard({
    required this.title,
    required this.subtitle,
    required this.selected,
    required this.onTap,
    super.key,
  });

  final String title;
  final String subtitle;
  final bool selected;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    return Semantics(
      button: true,
      selected: selected,
      child: Material(
        color: selected ? scheme.primaryContainer : scheme.surfaceContainerLow,
        shape: RoundedRectangleBorder(
          borderRadius: context.corners(AppRadii.lg),
          side: BorderSide(
            color: selected ? scheme.primary : scheme.outlineVariant,
            width: selected ? 2 : 1,
          ),
        ),
        child: InkWell(
          borderRadius: context.corners(AppRadii.lg),
          onTap: onTap,
          child: Padding(
            padding: const EdgeInsets.symmetric(
              horizontal: AppSpacing.sm,
              vertical: AppSpacing.md,
            ),
            child: Column(
              mainAxisAlignment: MainAxisAlignment.center,
              children: [
                Text(
                  title,
                  textAlign: TextAlign.center,
                  style: theme.textTheme.titleSmall?.copyWith(
                    fontWeight: FontWeight.w700,
                    color: selected ? scheme.onPrimaryContainer : null,
                  ),
                ),
                const SizedBox(height: AppSpacing.xxs),
                Text(
                  subtitle,
                  textAlign: TextAlign.center,
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: scheme.onSurfaceVariant,
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// The orange bell tile of the reminders step; it rings once on entry.
class _RingingBell extends ConsumerWidget {
  const _RingingBell();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final reduceMotion = ref.watch(
      settingsControllerProvider.select((settings) => settings.reduceMotion),
    );
    final animate = !reduceMotion && !MediaQuery.disableAnimationsOf(context);
    final tint = MadarCategory.now.colors(Theme.of(context).brightness);
    return TweenAnimationBuilder<double>(
      tween: Tween(begin: 0, end: animate ? 1 : 0),
      duration: animate ? const Duration(milliseconds: 1400) : Duration.zero,
      builder: (context, t, child) => Transform.rotate(
        angle: math.sin(t * math.pi * 6) * (1 - t) * .3,
        alignment: Alignment.topCenter,
        child: child,
      ),
      child: MadarBadge(
        icon: Icons.notifications_active_outlined,
        size: 72,
        background: tint.background,
        foreground: tint.foreground,
      ),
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
  const FirstRunGate({required this.child, this.onDone, super.key});

  final Widget child;
  final VoidCallback? onDone;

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
              builder: (_) => FirstRunFlow(
                onDone: () {
                  setState(() => _show = false);
                  widget.onDone?.call();
                },
              ),
            ),
          ],
        ),
    ],
  );
}
