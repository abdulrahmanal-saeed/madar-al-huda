import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../core/config/m3_runtime_scope.dart';
import '../../../core/content/app_settings.dart'
    show AppFeature, appSettingsProvider;
import '../../../core/content/content_news.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/platform/web_app.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/app_style.dart';
import '../../../core/widgets/madar_panel.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../application/settings_controller.dart';
import '../domain/app_settings.dart';
import 'settings_account.dart';
import 'settings_updates.dart';
import 'sources_screen.dart';

/// Language, appearance, accessibility, guest-mode and about.
class SettingsScreen extends ConsumerWidget {
  const SettingsScreen({super.key});

  static Key languageOptionKey(AppLanguage l) => ValueKey('language-$l');
  static Key themeOptionKey(AppThemePreference t) => ValueKey('theme-$t');
  static const Key reduceMotionKey = ValueKey('reduce-motion');
  static const Key seasonalKey = ValueKey('seasonal-decorations');

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final settings = ref.watch(settingsControllerProvider);
    final controller = ref.read(settingsControllerProvider.notifier);

    Future<void> run(Future<void> Function() action) async {
      final messenger = ScaffoldMessenger.of(context);
      final message = l10n.settingsSaveError;
      try {
        await action();
      } catch (_) {
        messenger.showSnackBar(SnackBar(content: Text(message)));
      }
    }

    final arabic = Localizations.localeOf(context).languageCode == 'ar';
    final m3Design = M3RuntimeScope.maybeOf(context)?.runtime.design;
    final dark = Theme.of(context).brightness == Brightness.dark;
    return Scaffold(
      appBar: AppBar(title: Text(l10n.settingsTitle)),
      body: MadarBackdrop(
        child: SafeArea(
          top: false,
          child: ListView(
            padding: const EdgeInsets.symmetric(vertical: AppSpacing.sm),
            children: [
              ResponsiveContent(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    const SizedBox(height: AppSpacing.sm),
                    if (m3Design != null && m3Design.enabled)
                      Center(
                        child: Padding(
                          padding: const EdgeInsets.only(bottom: AppSpacing.md),
                          child: M3ArtworkImage(
                            slot: dark ? 'logoDark' : 'logoLight',
                            width: 112,
                            height: 112,
                            semanticLabel: context.word(
                              AppWord.appName,
                              l10n.appTitle,
                            ),
                          ),
                        ),
                      ),
                    const MadarCard(
                      padding: EdgeInsets.zero,
                      child: SettingsAccount(),
                    ),
                    if (ref
                        .watch(appSettingsProvider)
                        .shows(AppFeature.stats)) ...[
                      const SizedBox(height: AppSpacing.md),
                      const _StatsHero(),
                    ],
                    _GroupHeader(arabic ? 'التطبيق' : 'App'),
                    MadarCard(
                      padding: EdgeInsets.zero,
                      child: Column(
                        children: [
                          _ChoiceRow(
                            icon: Icons.translate,
                            title: l10n.settingsLanguage,
                            segments: [
                              for (final language in AppLanguage.values)
                                _Segment(
                                  key: languageOptionKey(language),
                                  label: _languageLabel(context, language),
                                  selected: settings.language == language,
                                  onTap: () => run(
                                    () => controller.setLanguage(language),
                                  ),
                                ),
                            ],
                          ),
                          const _Divider(),
                          _ChoiceRow(
                            icon: Icons.palette_outlined,
                            title: l10n.settingsAppearance,
                            segments: [
                              for (final theme in AppThemePreference.values)
                                _Segment(
                                  key: themeOptionKey(theme),
                                  label: _themeLabel(context, theme),
                                  selected: settings.theme == theme,
                                  onTap: () =>
                                      run(() => controller.setTheme(theme)),
                                ),
                            ],
                          ),
                          const _Divider(),
                          SwitchListTile(
                            key: reduceMotionKey,
                            secondary: const MadarRowIcon(
                              Icons.motion_photos_off_outlined,
                            ),
                            title: Text(l10n.settingsReduceMotion),
                            subtitle: Text(l10n.settingsReduceMotionSubtitle),
                            value: settings.reduceMotion,
                            onChanged: (enabled) => run(
                              () =>
                                  controller.setReduceMotion(enabled: enabled),
                            ),
                          ),
                          const _Divider(),
                          SwitchListTile(
                            key: seasonalKey,
                            secondary: const MadarRowIcon(
                              Icons.celebration_outlined,
                            ),
                            title: Text(l10n.settingsSeasonal),
                            subtitle: Text(l10n.settingsSeasonalSubtitle),
                            value: settings.seasonalDecorations,
                            onChanged: (enabled) => run(
                              () => controller.setSeasonalDecorations(
                                enabled: enabled,
                              ),
                            ),
                          ),
                        ],
                      ),
                    ),
                    if (phoneOnlyFeatures) ...[
                      _GroupHeader(
                        arabic
                            ? 'التذكيرات والتحميلات'
                            : 'Reminders and downloads',
                      ),
                      MadarCard(
                        padding: EdgeInsets.zero,
                        child: Column(
                          children: [
                            ListTile(
                              key: const ValueKey('settings-reminders'),
                              leading: const MadarRowIcon(
                                Icons.notifications_none,
                                category: MadarCategory.now,
                              ),
                              title: Text(l10n.remindersTitle),
                              subtitle: Text(l10n.remindersSettingsSubtitle),
                              trailing: const Icon(Icons.chevron_right),
                              onTap: () => context.push(AppRoutes.reminders),
                            ),
                            const _Divider(),
                            ListTile(
                              key: const ValueKey('settings-downloads'),
                              leading: const MadarRowIcon(
                                Icons.download_for_offline_outlined,
                              ),
                              title: Text(l10n.downloadsTitle),
                              subtitle: Text(l10n.downloadsSettingsSubtitle),
                              trailing: const Icon(Icons.chevron_right),
                              onTap: () => context.push(AppRoutes.downloads),
                            ),
                          ],
                        ),
                      ),
                    ],
                    _GroupHeader(l10n.settingsAbout),
                    MadarCard(
                      padding: EdgeInsets.zero,
                      child: Column(
                        children: [
                          ListTile(
                            key: const ValueKey('settings-feedback'),
                            leading: const MadarRowIcon(
                              Icons.feedback_outlined,
                            ),
                            title: Text(l10n.feedbackTitle),
                            subtitle: Text(l10n.feedbackSettingsSubtitle),
                            trailing: const Icon(Icons.chevron_right),
                            onTap: () => context.push(AppRoutes.feedback),
                          ),
                          const SettingsUpdates(leading: _Divider()),
                          const _Divider(),
                          const ContentNewsTile(),
                          const _Divider(),
                          const PrivacyPolicyTile(),
                          const _Divider(),
                          ListTile(
                            key: const ValueKey('settings-sources'),
                            leading: const MadarRowIcon(
                              Icons.library_books_outlined,
                            ),
                            title: Text(l10n.sourcesTitle),
                            subtitle: Text(l10n.sourcesSubtitle),
                            trailing: const Icon(Icons.chevron_right),
                            onTap: () => Navigator.of(context).push(
                              MaterialPageRoute<void>(
                                builder: (_) => const SourcesScreen(),
                              ),
                            ),
                          ),
                          const _Divider(),
                          ListTile(
                            leading: const MadarRowIcon(Icons.info_outline),
                            title: Text(
                              context.word(AppWord.appName, l10n.appTitle),
                            ),
                            subtitle: Text(l10n.settingsAboutBody),
                          ),
                        ],
                      ),
                    ),
                    const SizedBox(height: AppSpacing.lg),
                  ],
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }

  static String _languageLabel(BuildContext context, AppLanguage language) =>
      switch (language) {
        AppLanguage.system => context.l10n.languageSystem,
        AppLanguage.arabic => context.l10n.languageArabic,
        AppLanguage.english => context.l10n.languageEnglish,
      };

  static String _themeLabel(BuildContext context, AppThemePreference theme) =>
      switch (theme) {
        AppThemePreference.system => context.l10n.themeSystem,
        AppThemePreference.light => context.l10n.themeLight,
        AppThemePreference.dark => context.l10n.themeDark,
      };
}

/// «My statistics», a plain card at the top of the settings.
class _StatsHero extends StatelessWidget {
  const _StatsHero();

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    return MadarCard(
      key: const ValueKey('settings-stats'),
      padding: const EdgeInsets.all(AppSpacing.lg),
      onTap: () => context.push(AppRoutes.stats),
      child: Row(
        children: [
          MadarBadge(
            icon: Icons.insights_outlined,
            size: 48,
            background: scheme.primaryContainer,
            foreground: scheme.onPrimaryContainer,
          ),
          const SizedBox(width: AppSpacing.md),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  l10n.statsTitle,
                  style: theme.textTheme.titleSmall?.copyWith(
                    fontSize: 15,
                    fontWeight: FontWeight.w600,
                  ),
                ),
                Text(
                  l10n.statsPrivate,
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: scheme.onSurfaceVariant,
                  ),
                ),
              ],
            ),
          ),
          Icon(Icons.chevron_right, color: scheme.onSurfaceVariant),
        ],
      ),
    );
  }
}

/// A setting row: its icon and title, then its choices as a segmented control
/// that shares the row's width equally, so no choice drops to a second line
/// in either language.
class _ChoiceRow extends StatelessWidget {
  const _ChoiceRow({
    required this.icon,
    required this.title,
    required this.segments,
  });

  final IconData icon;
  final String title;
  final List<Widget> segments;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Padding(
      padding: const EdgeInsets.all(AppSpacing.lg),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              MadarRowIcon(icon),
              const SizedBox(width: AppSpacing.md),
              Expanded(
                child: Text(
                  title,
                  style: theme.textTheme.titleSmall?.copyWith(
                    fontSize: 15,
                    fontWeight: FontWeight.w600,
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: AppSpacing.md),
          DecoratedBox(
            decoration: BoxDecoration(
              color: theme.colorScheme.surfaceContainer,
              borderRadius: context.corners(12),
            ),
            child: Padding(
              padding: const EdgeInsets.all(4),
              child: Row(
                children: [
                  for (final segment in segments) Expanded(child: segment),
                ],
              ),
            ),
          ),
        ],
      ),
    );
  }
}

class _Segment extends StatelessWidget {
  const _Segment({
    required this.label,
    required this.selected,
    required this.onTap,
    super.key,
  });

  final String label;
  final bool selected;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Semantics(
      button: true,
      selected: selected,
      child: Material(
        color: selected ? scheme.primaryContainer : Colors.transparent,
        borderRadius: BorderRadius.circular(9),
        child: InkWell(
          borderRadius: BorderRadius.circular(9),
          onTap: onTap,
          child: Padding(
            padding: const EdgeInsets.symmetric(
              horizontal: AppSpacing.xs,
              vertical: 10,
            ),
            child: FittedBox(
              fit: BoxFit.scaleDown,
              child: Text(
                label,
                maxLines: 1,
                textAlign: TextAlign.center,
                style: TextStyle(
                  fontSize: 13,
                  fontWeight: selected ? FontWeight.w600 : FontWeight.w500,
                  color: selected
                      ? scheme.onPrimaryContainer
                      : scheme.onSurface,
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}

class _GroupHeader extends StatelessWidget {
  const _GroupHeader(this.text);

  final String text;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Padding(
      padding: const EdgeInsetsDirectional.fromSTEB(
        AppSpacing.lg,
        AppSpacing.lg,
        AppSpacing.lg,
        AppSpacing.xs,
      ),
      child: Semantics(
        header: true,
        child: Text(
          text,
          style: theme.textTheme.labelMedium?.copyWith(
            color: theme.colorScheme.onSurfaceVariant,
            fontSize: 12,
            fontWeight: FontWeight.w600,
          ),
        ),
      ),
    );
  }
}

class _Divider extends StatelessWidget {
  const _Divider();

  @override
  Widget build(BuildContext context) => const Padding(
    padding: EdgeInsets.zero,
    child: Divider(indent: AppSpacing.lg, endIndent: AppSpacing.lg),
  );
}

class PrivacyPolicyTile extends StatelessWidget {
  const PrivacyPolicyTile({super.key});

  @override
  Widget build(BuildContext context) {
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    return ListTile(
      key: const ValueKey('settings-privacy'),
      leading: const MadarRowIcon(Icons.privacy_tip_outlined),
      title: Text(ar ? 'سياسة الخصوصية' : 'Privacy policy'),
      trailing: const Icon(Icons.open_in_new),
      onTap: () async {
        final uri = Uri.https('quran.abdulrahmanalsaeed.com', '/privacy/');
        await launchUrl(uri, mode: LaunchMode.externalApplication);
      },
    );
  }
}
