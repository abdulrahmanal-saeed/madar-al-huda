/// Search inside one tafsir book, over the installed copy or the server.
library;

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_tokens.dart';
import '../application/tafsir_providers.dart';
import '../domain/tafsir_models.dart';
import 'tafsir_view.dart';

Future<void> showTafsirSearch(
  BuildContext context, {
  required TafsirBook book,
  required ValueChanged<String> onSelected,
}) => showModalBottomSheet<void>(
  context: context,
  isScrollControlled: true,
  useSafeArea: true,
  showDragHandle: true,
  builder: (_) => FractionallySizedBox(
    heightFactor: 0.85,
    child: _TafsirSearchSheet(book: book, onSelected: onSelected),
  ),
);

class _TafsirSearchSheet extends ConsumerStatefulWidget {
  const _TafsirSearchSheet({required this.book, required this.onSelected});

  final TafsirBook book;
  final ValueChanged<String> onSelected;

  @override
  ConsumerState<_TafsirSearchSheet> createState() => _TafsirSearchSheetState();
}

class _TafsirSearchSheetState extends ConsumerState<_TafsirSearchSheet> {
  final _controller = TextEditingController();
  String _term = '';

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    final page = _term.length < 2
        ? null
        : ref.watch(tafsirSearchProvider((book: widget.book.id, term: _term)));
    return Padding(
      padding: EdgeInsets.only(
        left: AppSpacing.md,
        right: AppSpacing.md,
        bottom: MediaQuery.viewInsetsOf(context).bottom + AppSpacing.md,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            '${l10n.tafsirSearch}${context.labelSeparator}${widget.book.name(language)}',
            style: Theme.of(context).textTheme.titleMedium,
          ),
          TextField(
            controller: _controller,
            autofocus: true,
            textInputAction: TextInputAction.search,
            decoration: InputDecoration(
              hintText: l10n.tafsirSearchHint,
              prefixIcon: const Icon(Icons.search),
            ),
            onChanged: (value) => setState(() => _term = value.trim()),
          ),
          const SizedBox(height: AppSpacing.sm),
          Expanded(
            child: page == null
                ? const SizedBox.shrink()
                : page.when(
                    loading: () =>
                        const Center(child: CircularProgressIndicator()),
                    error: (error, _) =>
                        Center(child: Text(tafsirErrorMessage(context, error))),
                    data: (result) {
                      if (result.hits.isEmpty) {
                        return Center(child: Text(l10n.tafsirSearchEmpty));
                      }
                      return Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            l10n.tafsirSearchTotal(
                              decimalFormat(language).format(result.total),
                            ),
                            style: Theme.of(context).textTheme.labelMedium,
                          ),
                          Expanded(
                            child: ListView.separated(
                              itemCount: result.hits.length,
                              separatorBuilder: (_, _) =>
                                  const Divider(height: 1),
                              itemBuilder: (context, index) {
                                final hit = result.hits[index];
                                return ListTile(
                                  title: Text(hit.ayah),
                                  subtitle: Text(
                                    hit.excerpt,
                                    maxLines: 3,
                                    overflow: TextOverflow.ellipsis,
                                  ),
                                  onTap: () {
                                    Navigator.pop(context);
                                    widget.onSelected(hit.ayah);
                                  },
                                );
                              },
                            ),
                          ),
                        ],
                      );
                    },
                  ),
          ),
        ],
      ),
    );
  }
}
