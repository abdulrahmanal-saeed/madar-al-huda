import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/content/library_defaults.dart';
import '../../../core/storage/storage_providers.dart';
import '../../../core/theme/brand_colors.dart';

/// Background of the Mushaf page, independent of the app theme.
enum ReadingPaper { auto, light, warm, night, amber }

/// How the Mushaf is read: one whole page that fits the screen, a continuous
/// vertical scroll, a sideways swipe page by page, or a turning paper page.
enum ReadingMode { page, scroll, swipe, flip }

/// How the Mushaf opens for someone who has never changed its settings.
const defaultReadingMode = ReadingMode.page;

typedef ReadingPreferences = ({
  double fontSize,
  ReadingPaper paper,
  ReadingMode mode,
});

const defaultReadingFontSize = 27.0;
const minReadingFontSize = 20.0;
const maxReadingFontSize = 40.0;

/// Colours of one page background.
typedef PaperColors = ({Color paper, Color ink, Color border, Color banner});

PaperColors paperColors(ReadingPaper paper, ThemeData theme) {
  final colors = theme.colorScheme;
  final dark = theme.brightness == Brightness.dark;
  return switch (paper) {
    ReadingPaper.light => BrandColors.lightReadingPaper,
    ReadingPaper.warm => BrandColors.warmReadingPaper,
    ReadingPaper.night => BrandColors.nightReadingPaper,
    ReadingPaper.amber => BrandColors.amberReadingPaper,
    ReadingPaper.auto => (
      paper: dark
          ? colors.surfaceContainerLow
          : Color.lerp(colors.surface, colors.surfaceContainerLow, .5)!,
      ink: colors.onSurface,
      border: dark ? colors.outline : colors.surfaceContainerHigh,
      banner: dark ? colors.secondaryContainer : colors.surfaceContainer,
    ),
  };
}

/// Full-screen reading: the Mushaf hides its bars and the tab bar.
final readingFocusProvider = NotifierProvider<ReadingFocus, bool>(
  ReadingFocus.new,
);

class ReadingFocus extends Notifier<bool> {
  @override
  bool build() => false;

  void set(bool value) => state = value;
}

final readingPreferencesProvider =
    NotifierProvider<ReadingPreferencesController, ReadingPreferences>(
      ReadingPreferencesController.new,
    );

class ReadingPreferencesController extends Notifier<ReadingPreferences> {
  static const key = 'quran.reading.v1';
  Future<void> _save = Future.value();

  /// Chosen now and still being written.
  ReadingPreferences? _chosen;

  @override
  ReadingPreferences build() {
    final raw = ref.watch(keyValueStoreProvider).getString(key);
    // Anything saved is a choice about all three; only a reader who never
    // changed one starts from the owner's defaults.
    if (raw == null) {
      final fresh = _started(ref.watch(startingDefaultsProvider));
      return _chosen ?? fresh;
    }
    try {
      final data = jsonDecode(raw) as Map<String, Object?>;
      final size = data['fontSize'];
      return (
        fontSize: size is num
            ? size.toDouble().clamp(minReadingFontSize, maxReadingFontSize)
            : defaultReadingFontSize,
        paper:
            ReadingPaper.values
                .where((paper) => paper.name == data['paper'])
                .firstOrNull ??
            ReadingPaper.auto,
        mode:
            ReadingMode.values
                .where((mode) => mode.name == data['mode'])
                .firstOrNull ??
            // Settings saved before there was a choice: that reader scrolls.
            ReadingMode.scroll,
      );
    } on Object {
      return _fresh;
    }
  }

  static ReadingPreferences _started(LibraryDefaults owner) => (
    fontSize: owner.fontSize ?? _fresh.fontSize,
    paper: ReadingPaper.values.asNameMap()[owner.paper] ?? _fresh.paper,
    mode: ReadingMode.values.asNameMap()[owner.readingMode] ?? _fresh.mode,
  );

  static const ReadingPreferences _fresh = (
    fontSize: defaultReadingFontSize,
    paper: ReadingPaper.auto,
    mode: defaultReadingMode,
  );

  Future<void> setFontSize(double size) => _update((
    fontSize: size.clamp(minReadingFontSize, maxReadingFontSize),
    paper: state.paper,
    mode: state.mode,
  ));

  Future<void> setPaper(ReadingPaper paper) =>
      _update((fontSize: state.fontSize, paper: paper, mode: state.mode));

  Future<void> setMode(ReadingMode mode) =>
      _update((fontSize: state.fontSize, paper: state.paper, mode: mode));

  Future<void> _update(ReadingPreferences next) {
    state = _chosen = next;
    final store = ref.read(keyValueStoreProvider);
    final write = _save.then(
      (_) => store.setString(
        key,
        jsonEncode({
          'fontSize': next.fontSize,
          'paper': next.paper.name,
          'mode': next.mode.name,
        }),
      ),
    );
    _save = write.then<void>((_) {}, onError: (Object _, StackTrace _) {});
    return write;
  }
}
