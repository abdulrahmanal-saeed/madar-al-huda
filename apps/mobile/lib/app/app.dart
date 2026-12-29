import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../core/config/m3_config_controller.dart';
import '../core/config/m3_runtime_scope.dart';
import '../core/content/content_news.dart';
import '../core/content/feature_preview.dart';
import '../core/localization/app_locales.dart';
import '../core/localization/l10n_extension.dart';
import '../core/routing/app_sections.dart';
import '../core/storage/storage_providers.dart';
import '../core/theme/app_theme.dart';
import '../core/theme/app_tokens.dart';
import '../core/theme/remote_theme.dart';
import '../core/widgets/madar_media.dart';
import '../features/academy/data/academy_made_data.dart';
import '../features/academy/presentation/academy_names.dart';
import '../features/academy/presentation/academy_warm_up.dart';
import '../features/account/presentation/account_sync_runner.dart';
import '../features/downloads/presentation/download_notice_sync.dart';
import '../features/fajr_alarm/application/fajr_alarm_controller.dart';
import '../features/hadith/presentation/hadith_auto_download.dart';
import '../features/library/application/library_texts_sync.dart';
import '../features/prayer/application/prayer_widget_sync.dart';
import '../features/quran/data/recitation_resume.dart';
import '../features/quran/presentation/mushaf_auto_download.dart';
import '../features/reminders/application/reminder_settings_controller.dart';
import '../features/reminders/application/reminder_sync.dart';
import '../features/reminders/presentation/exact_alarm_prompt.dart';
import '../features/settings/application/settings_controller.dart';
import '../features/settings/domain/app_settings.dart';
import '../features/settings/presentation/app_update_widgets.dart';
import '../features/tafsir/presentation/tafsir_auto_download.dart';
import '../features/worship/application/worship_location.dart';
import 'app_router.dart';
import 'deep_links.dart';
import 'first_run.dart';
import 'preview_asks.dart';
import 'season_look_sync.dart';
import 'season_view.dart';
import 'startup_splash.dart';

/// Root widget. Wires settings (language, theme, motion) into MaterialApp.
class MadarApp extends ConsumerStatefulWidget {
  const MadarApp({this.showStartupSplash = true, super.key});

  final bool showStartupSplash;

  @override
  ConsumerState<MadarApp> createState() => _MadarAppState();
}

class _MadarAppState extends ConsumerState<MadarApp> {
  late final AppLifecycleListener _lifecycle;

  @override
  void initState() {
    super.initState();
    _lifecycle = AppLifecycleListener(
      onResume: () {
        unawaited(ref.read(m3ConfigControllerProvider.notifier).onAppResumed());
      },
    );
  }

  @override
  void dispose() {
    _lifecycle.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final settings = ref.watch(settingsControllerProvider);
    // Kept before the router starts: on the web it writes the page's own
    // address over the one the private preview was opened with.
    ref.read(previewAddressProvider);
    final router = ref.watch(appRouterProvider);
    final remote = ref.watch(remoteThemeProvider);
    final view = ref.watch(seasonViewProvider);
    final season = view.season;
    final m3Runtime = view.runtime;
    final m3Preview = ref.watch(
      m3ConfigControllerProvider.select((state) => state.isPreview),
    );
    final asks = ref.watch(previewAsksProvider);
    // The owner may ask the preview to open on the gallery of parts, or on
    // another screen than Home.
    ref.listen(m3ConfigControllerProvider.select((state) => state.isPreview), (
      _,
      preview,
    ) {
      final open = ref.read(previewAsksProvider).open;
      if (preview && open != null) router.go(open);
    });
    final m3Design = m3Runtime.design.enabled ? m3Runtime.design.runtime : null;
    final highContrast = MediaQuery.maybeOf(context)?.highContrast ?? false;

    return MaterialApp.router(
      debugShowCheckedModeBanner: false,
      onGenerateTitle: (context) => AppLocalizations.of(context).appTitle,
      routerConfig: router,
      // null → follow the device language via localeListResolutionCallback.
      locale: asks.language ?? settings.language.locale,
      supportedLocales: AppLocales.supported,
      // material_ui bundles the Material, Cupertino and Widgets delegates.
      localizationsDelegates: [
        AcademyNamesDelegate(ref.watch(academyCoreProvider)),
        ...GlobalMaterialLocalizations.delegates,
      ],
      localeListResolutionCallback: (deviceLocales, _) =>
          AppLocales.resolveDeviceLocale(deviceLocales),
      // The owner's preview may ask for one side of the look.
      themeMode: asks.mode ?? settings.theme.themeMode,
      theme: AppTheme.light(
        campaign: view.colors(dark: false),
        look: m3Runtime.style.look,
        reduceMotion: settings.reduceMotion,
        remote: remote,
        season: season,
        design: m3Design,
        highContrast: highContrast,
      ),
      darkTheme: AppTheme.dark(
        black: settings.theme == AppThemePreference.black,
        campaign: view.colors(dark: true),
        look: m3Runtime.style.look,
        reduceMotion: settings.reduceMotion,
        remote: remote,
        season: season,
        design: m3Design,
        highContrast: highContrast,
      ),
      builder: (context, child) {
        final device = MediaQuery.of(context);
        final media = asks.text == null
            ? device
            : device.copyWith(textScaler: TextScaler.linear(asks.text!));
        final scale = m3Design?.tokens.baseTextScale ?? remote?.textScale ?? 1;
        final content = settings.reduceMotion || scale != 1 || asks.text != null
            ? MediaQuery(
                data: media.copyWith(
                  disableAnimations:
                      settings.reduceMotion || media.disableAnimations,
                  // The dashboard's base text size multiplies the user's own
                  // system setting rather than replacing it.
                  textScaler: scale == 1
                      ? media.textScaler
                      : TextScaler.linear(
                          media.textScaler.scale(14) / 14 * scale,
                        ),
                ),
                child: child!,
              )
            : child!;
        final synced = ContentNewsSync(
          quiet: ref.watch(
            reminderSettingsProvider.select(
              (s) => (start: s.quietStartMinutes, end: s.quietEndMinutes),
            ),
          ),
          child: DeepLinks(
            child: AccountSyncRunner(
              child: ReminderSync(
                child: FajrAlarmSync(
                  child: SeasonLookSync(
                    child: PrayerWidgetSync(
                      child: MushafAutoDownload(
                        child: HadithAutoDownload(
                          child: TafsirAutoDownload(
                            child: LibraryTextsSync(
                              child: AcademyWarmUp(
                                child: RecitationMemory(
                                  child: DownloadNoticeSync(child: content),
                                ),
                              ),
                            ),
                          ),
                        ),
                      ),
                    ),
                  ),
                ),
              ),
            ),
          ),
        );
        final garland = view.garland(
          dark: Theme.of(context).brightness == Brightness.dark,
        );
        // Always the same tree: a season that opens or closes while someone
        // reads or listens only adds or removes the garland above.
        final decorated = Stack(
          fit: StackFit.expand,
          children: [
            if (m3Preview)
              PreviewFocus(block: asks.focus, child: synced)
            else
              synced,
            if (garland != null)
              Align(
                alignment: Alignment.topCenter,
                child: IgnorePointer(
                  child: ConstrainedBox(
                    constraints: const BoxConstraints(maxHeight: 96),
                    child: Image(
                      key: const ValueKey('season-garland'),
                      image: garland,
                      width: 384,
                      fit: BoxFit.contain,
                      excludeFromSemantics: true,
                      errorBuilder: (_, _, _) => const SizedBox.shrink(),
                    ),
                  ),
                ),
              ),
          ],
        );
        // A required update blocks everything, the first run included.
        final scope = M3RuntimeScope(
          runtime: m3Runtime,
          artwork: view.artwork,
          child: decorated,
        );
        if (!widget.showStartupSplash) {
          return M3RuntimeScope(
            runtime: m3Runtime,
            artwork: view.artwork,
            child: AppUpdateGate(child: scope),
          );
        }
        // First-run setup waits under the splash. Later launches only refresh
        // the location.
        final returning = firstRunDone(ref.read(keyValueStoreProvider));
        // The owner's preview shows the design at once. It asks nothing and
        // leaves the first run for a real visit in the same browser.
        final looking =
            m3Preview ||
            ref
                .read(previewAddressProvider)
                .queryParameters
                .containsKey('m3_preview');
        return M3RuntimeScope(
          runtime: m3Runtime,
          artwork: view.artwork,
          child: StartupSplash(
            season: season,
            onDismissed: () {
              if (returning && !looking) {
                unawaited(_setUp(context, ref));
              }
            },
            child: AppUpdateGate(
              child: returning || looking
                  ? decorated
                  : FirstRunGate(
                      onDone: () => unawaited(_askExactAlarms(ref)),
                      child: decorated,
                    ),
            ),
          ),
        );
      },
    );
  }

  /// One question at a time. Exact alarms come first: finding the location
  /// can take a while, and its question may not be needed.
  Future<void> _setUp(BuildContext context, WidgetRef ref) async {
    await _askExactAlarms(ref);
    if (context.mounted) await _setUpLocation(context, ref);
  }

  Future<void> _askExactAlarms(WidgetRef ref) async {
    if (kIsWeb || defaultTargetPlatform != TargetPlatform.android) return;
    final navigatorKey = ref
        .read(appRouterProvider)
        .routerDelegate
        .navigatorKey;
    await askExactAlarmsAtStartup(
      ref,
      () => navigatorKey.currentContext,
      wanted:
          ref.read(reminderSettingsProvider).anyEnabled ||
          ref.read(fajrAlarmProvider).on,
    );
  }

  Future<void> _setUpLocation(BuildContext context, WidgetRef ref) async {
    if (kIsWeb ||
        defaultTargetPlatform != TargetPlatform.android ||
        (!managedReleaseEnabled &&
            AppSection.qibla.status.isGated &&
            AppSection.prayerTimes.status.isGated)) {
      return;
    }
    final navigatorKey = ref
        .read(appRouterProvider)
        .routerDelegate
        .navigatorKey;
    final controller = ref.read(worshipLocationProvider.notifier);
    if (!await controller.locateAtStartup() || !context.mounted) return;
    final navigator = navigatorKey.currentState;
    if (navigator == null || !navigator.mounted) return;
    final allow = await showDialog<bool>(
      context: navigator.context,
      builder: (context) {
        final l10n = context.l10n;
        return AlertDialog(
          title: Text(l10n.startupLocationTitle),
          content: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const LocationHero(height: 150),
              const SizedBox(height: AppSpacing.lg),
              Text(l10n.startupLocationExplanation),
            ],
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(context, false),
              child: Text(l10n.startupLocationLater),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(context, true),
              child: Text(l10n.useLocation),
            ),
          ],
        );
      },
    );
    if (!context.mounted) return;
    if (allow == true) {
      await controller.useDevice();
    } else {
      try {
        await controller.deferDeviceAtStartup();
      } catch (_) {
        // Dismissing location setup leaves the app usable if storage fails.
      }
    }
  }
}
