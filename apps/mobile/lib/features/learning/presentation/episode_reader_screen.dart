import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/text/reading_markdown.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/responsive_content.dart';
import '../data/episode_texts.dart';
import '../data/learning_catalog.dart';

/// Reads the written text of an episode, with the previous and next
/// readable episodes one tap away. [onListen] plays the same episode.
class EpisodeReaderScreen extends ConsumerStatefulWidget {
  const EpisodeReaderScreen({
    required this.series,
    required this.episodes,
    required this.initial,
    this.onListen,
    super.key,
  });

  final LearningSeries series;

  /// The episodes that have a text, in order.
  final List<LessonEpisode> episodes;
  final int initial;
  final void Function(LessonEpisode episode)? onListen;

  @override
  ConsumerState<EpisodeReaderScreen> createState() =>
      _EpisodeReaderScreenState();
}

class _EpisodeReaderScreenState extends ConsumerState<EpisodeReaderScreen> {
  late int _index = widget.episodes
      .indexWhere((episode) => episode.number == widget.initial)
      .clamp(0, widget.episodes.length - 1);
  double _scale = 1;
  final _scroll = ScrollController();

  @override
  void dispose() {
    _scroll.dispose();
    super.dispose();
  }

  void _go(int index) {
    setState(() => _index = index);
    if (_scroll.hasClients) _scroll.jumpTo(0);
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final language = Localizations.localeOf(context).languageCode;
    final arabic = language == 'ar';
    final number = decimalFormat(language).format;
    final episode = widget.episodes[_index];
    final title = episode.title == null
        ? l10n.learningEpisodeNumber(number(episode.number))
        : localizedIn(episode.title!, language);
    final text = ref.watch(
      episodeTextProvider((series: widget.series.id, episode: episode.number)),
    );
    final base = TextStyle(
      fontFamily: AppTheme.readingFontFamily,
      fontSize: 19 * _scale,
      height: 1.9,
      color: scheme.onSurface,
    );
    return Scaffold(
      appBar: AppBar(
        title: Text(widget.series.title(language)),
        actions: [
          IconButton(
            tooltip: arabic ? 'تصغير الخط' : 'Smaller text',
            onPressed: _scale > .8 ? () => setState(() => _scale -= .1) : null,
            icon: const Icon(Icons.text_decrease),
          ),
          IconButton(
            tooltip: arabic ? 'تكبير الخط' : 'Larger text',
            onPressed: _scale < 1.6 ? () => setState(() => _scale += .1) : null,
            icon: const Icon(Icons.text_increase),
          ),
        ],
      ),
      body: ListView(
        key: const Key('episode-reader'),
        controller: _scroll,
        padding: const EdgeInsets.only(bottom: AppSpacing.xxl),
        children: [
          ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                const SizedBox(height: AppSpacing.lg),
                Text(
                  l10n.learningEpisodeNumber(number(episode.number)),
                  style: theme.textTheme.labelLarge?.copyWith(
                    color: scheme.primary,
                  ),
                ),
                const SizedBox(height: AppSpacing.xs),
                Text(
                  title,
                  style: theme.textTheme.headlineSmall?.copyWith(
                    fontWeight: FontWeight.w700,
                  ),
                ),
                if (widget.onListen != null &&
                    episode.media.containsKey(LessonFormat.audio)) ...[
                  const SizedBox(height: AppSpacing.md),
                  Align(
                    alignment: AlignmentDirectional.centerStart,
                    child: OutlinedButton.icon(
                      key: const Key('episode-reader-listen'),
                      onPressed: () => widget.onListen!(episode),
                      icon: const Icon(Icons.headphones_outlined),
                      label: Text(arabic ? 'استمع للحلقة' : 'Listen'),
                    ),
                  ),
                ],
                const SizedBox(height: AppSpacing.lg),
                const Divider(height: 1),
                const SizedBox(height: AppSpacing.lg),
                switch (text) {
                  AsyncData(value: final EpisodeText value) =>
                    SelectableText.rich(
                      TextSpan(
                        children: readingSpans(
                          value.inLanguage(language),
                          base,
                        ),
                      ),
                      key: const Key('episode-reader-text'),
                      textAlign: TextAlign.start,
                    ),
                  AsyncLoading() => const Padding(
                    padding: EdgeInsets.all(AppSpacing.xl),
                    child: Center(child: MadarLoader()),
                  ),
                  _ => Text(
                    arabic
                        ? 'تعذر تحميل النص. تحقق من الاتصال ثم حاول مرة أخرى.'
                        : 'The text could not be loaded. Check your connection and try again.',
                    style: theme.textTheme.bodyLarge,
                  ),
                },
                const SizedBox(height: AppSpacing.xl),
                Row(
                  children: [
                    if (_index > 0)
                      Expanded(
                        child: OutlinedButton.icon(
                          key: const Key('episode-reader-previous'),
                          onPressed: () => _go(_index - 1),
                          icon: const Icon(Icons.chevron_left),
                          label: Text(arabic ? 'الحلقة السابقة' : 'Previous'),
                        ),
                      )
                    else
                      const Spacer(),
                    const SizedBox(width: AppSpacing.md),
                    if (_index < widget.episodes.length - 1)
                      Expanded(
                        child: FilledButton.icon(
                          key: const Key('episode-reader-next'),
                          onPressed: () => _go(_index + 1),
                          icon: const Icon(Icons.chevron_right),
                          label: Text(arabic ? 'الحلقة التالية' : 'Next'),
                        ),
                      )
                    else
                      const Spacer(),
                  ],
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
