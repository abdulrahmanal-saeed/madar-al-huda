/// Renders a stored tafsir passage with the app's typography.
///
/// The words come from [parseTafsirHtml], which only understands a small,
/// safe tag set; nothing is ever rendered as raw HTML or fetched from a URL.
library;

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_theme.dart';
import '../application/tafsir_providers.dart';
import '../domain/tafsir_models.dart';
import '../domain/tafsir_text.dart';

class TafsirHtml extends StatelessWidget {
  const TafsirHtml({
    super.key,
    required this.html,
    required this.language,
    this.scale = 1,
    this.selectable = true,
  });

  final String html;

  /// `ar` or `en`: the passage's own language.
  final String language;
  final double scale;
  final bool selectable;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final blocks = parseTafsirHtml(html);
    final size = (language == 'ar' ? 17.0 : 16.0) * scale;
    final height = language == 'ar' ? 2.0 : 1.6;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        for (final block in blocks)
          Padding(
            padding: EdgeInsets.only(
              top: block.level > 0 ? 14 : 0,
              bottom: block.level > 0 ? 6 : 10,
            ),
            child: switch (block.level) {
              1 || 2 => Text.rich(
                _span(
                  context,
                  block,
                  size * 1.15,
                  block.level == 2 ? 1.9 : 1.8,
                  theme,
                ),
                textDirection: _direction(language),
              ),
              3 || 4 || 5 || 6 => Text.rich(
                _span(context, block, size * 1.05, 1.9, theme),
                textDirection: _direction(language),
              ),
              _ =>
                selectable
                    ? SelectableText.rich(
                        _span(context, block, size, height, theme),
                        textDirection: _direction(language),
                      )
                    : Text.rich(
                        _span(context, block, size, height, theme),
                        textDirection: _direction(language),
                      ),
            },
          ),
      ],
    );
  }

  TextSpan _span(
    BuildContext context,
    TafsirBlock block,
    double size,
    double height,
    ThemeData theme,
  ) {
    final base = theme.textTheme.bodyLarge?.copyWith(
      fontSize: size,
      height: height,
      color: theme.colorScheme.onSurface,
    );
    final heading = theme.textTheme.titleMedium?.copyWith(
      fontSize: size,
      height: height,
      fontWeight: FontWeight.w600,
      color: theme.colorScheme.primary,
    );
    return TextSpan(
      style: block.level > 0 ? heading : base,
      children: [
        if (block.listItem) const TextSpan(text: '• '),
        for (final run in block.runs)
          TextSpan(
            text: run.text,
            style: TextStyle(
              fontWeight: run.bold ? FontWeight.w600 : null,
              fontStyle: run.italic ? FontStyle.italic : null,
              color: run.rtl || run.ltr ? theme.colorScheme.onSurface : null,
              fontFamily: run.rtl ? AppTheme.quranFontFamily : null,
              fontSize: run.rtl ? size * 1.05 : null,
              height: run.rtl ? 2.1 : null,
            ),
          ),
      ],
    );
  }

  static TextDirection _direction(String language) =>
      language == 'en' ? TextDirection.ltr : TextDirection.rtl;
}

/// A short, translated message for a failed tafsir operation.
String tafsirErrorMessage(BuildContext context, Object error) {
  final l10n = context.l10n;
  if (error is TafsirException) {
    switch (error.problem) {
      case TafsirProblem.space:
        return l10n.tafsirNotEnoughSpace;
      case TafsirProblem.checksum:
        return l10n.tafsirChecksumFailed;
      case TafsirProblem.corrupt:
        return l10n.tafsirCorruptFile;
      case TafsirProblem.notInstalled:
        return l10n.tafsirNotDownloaded;
      default:
        break;
    }
  }
  return l10n.readerTafsirUnavailable;
}

/// The reading text size control shared by the sheet and the manager.
class TafsirTextSizeButtons extends ConsumerWidget {
  const TafsirTextSizeButtons({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final scale = ref.watch(tafsirTextScaleProvider);
    final l10n = context.l10n;
    return Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        IconButton(
          tooltip: l10n.tafsirTextSmaller,
          onPressed: scale <= TafsirTextScale.min
              ? null
              : () =>
                    ref.read(tafsirTextScaleProvider.notifier).set(scale - 0.1),
          icon: const Icon(Icons.text_decrease),
        ),
        Text('${(scale * 100).round()}%'),
        IconButton(
          tooltip: l10n.tafsirTextLarger,
          onPressed: scale >= TafsirTextScale.max
              ? null
              : () =>
                    ref.read(tafsirTextScaleProvider.notifier).set(scale + 0.1),
          icon: const Icon(Icons.text_increase),
        ),
      ],
    );
  }
}

/// `1` becomes the localised digit in the reader's language.
String tafsirDigits(BuildContext context, int value) =>
    decimalFormat(Localizations.localeOf(context).languageCode).format(value);
