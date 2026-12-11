import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/widgets/madar_surfaces.dart';
import '../data/journey_downloads.dart';
import '../data/journey_offline.dart';
import '../data/journey_repository.dart';
import 'journey_unit_label.dart';

Future<void> showJourneyDownloads(
  BuildContext context, {
  required List<int> orders,
  required JourneyQuery Function(int) query,
  required JourneyUnitLabel Function(BuildContext, int) label,
  bool selectAll = false,
}) => showModalBottomSheet<void>(
  context: context,
  isScrollControlled: true,
  showDragHandle: true,
  useSafeArea: true,
  builder: (_) => FractionallySizedBox(
    heightFactor: 0.8,
    child: _JourneyDownloads(
      orders: orders,
      query: query,
      selectAll: selectAll,
      label: label,
    ),
  ),
);

class _JourneyDownloads extends ConsumerStatefulWidget {
  const _JourneyDownloads({
    required this.orders,
    required this.query,
    required this.selectAll,
    required this.label,
  });

  final List<int> orders;
  final JourneyQuery Function(int) query;
  final bool selectAll;
  final JourneyUnitLabel Function(BuildContext, int) label;

  @override
  ConsumerState<_JourneyDownloads> createState() => _JourneyDownloadsState();
}

class _JourneyDownloadsState extends ConsumerState<_JourneyDownloads> {
  late final _selected = widget.selectAll ? widget.orders.toSet() : <int>{};
  final _saved = <int>{};
  bool _busy = true;
  bool _includeMedia = false;
  String? _message;

  JourneyOffline get _storage => ref.read(journeyOfflineProvider);
  String _text(String ar, String en) => journeyText(context, ar, en);

  @override
  void initState() {
    super.initState();
    _run(() async {});
  }

  Future<void> _run(Future<void> Function() work) async {
    setState(() {
      _busy = true;
      _message = null;
    });
    final storage = _storage;
    try {
      await work();
      final saved = <int>{};
      for (final order in widget.orders) {
        if (!mounted) return;
        if (await storage.read(order) != null) saved.add(order);
      }
      if (!mounted) return;
      _saved
        ..clear()
        ..addAll(saved);
    } on Exception {
      if (mounted) {
        _message = _text(
          'تعذّر إكمال العملية.',
          'Could not complete the action.',
        );
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  /// One press downloads what is selected: no sizes to review first.
  Future<void> _download() async {
    final plan = await JourneyDownloadPlan.prepare(
      ref.read(journeyRepositoryProvider),
      _storage,
      _selected.map(widget.query),
      language: Localizations.localeOf(context).languageCode,
      includeMedia: _includeMedia,
    );
    if (!mounted) return;
    final failures = plan.files == 0 ? 0 : await plan.save(_storage);
    if (!mounted) return;
    final notes = [
      if (failures > 0)
        _text(
          'تعذّر تنزيل ${journeyNumber(context, failures)} من الملفات، اضغط تنزيل لإعادة المحاولة.',
          '$failures files could not be downloaded. Press Download to retry.',
        )
      else if (plan.files > 0)
        _text('تم التنزيل.', 'Downloaded.')
      else if (plan.unavailable == 0)
        _text('المحدد محفوظ بالفعل.', 'Already saved.'),
      if (plan.unavailable > 0)
        _text(
          '${journeyNumber(context, plan.unavailable)} من الوحدات غير متاحة للتنزيل الآن.',
          '${plan.unavailable} units are currently unavailable to download.',
        ),
    ];
    _message = notes.join(' ');
  }

  Future<void> _remove() async {
    final storage = _storage;
    for (final order in _selected.intersection(_saved)) {
      await storage.remove(order);
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final tint = MadarCategory.quran.colors(theme.brightness);
    final all = _selected.length == widget.orders.length;
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 16),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            widget.orders.length > 4
                ? _text('حمّل الختمة', 'Download the journey')
                : _text('حمّل الجزء', 'Download this juz'),
            style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w700),
          ),
          const SizedBox(height: 4),
          Text(
            _text(
              'النص والتفسير للوحدات التي تختارها، لتقرأ بلا إنترنت.',
              'The text and tafsir of the units you pick, to read offline.',
            ),
            style: TextStyle(
              fontSize: 13,
              color: theme.colorScheme.onSurfaceVariant,
            ),
          ),
          const SizedBox(height: 10),
          Row(
            children: [
              Expanded(
                child: Text(
                  _text(
                    'محفوظ ${journeyNumber(context, _saved.length)} من ${journeyNumber(context, widget.orders.length)}',
                    '${_saved.length} of ${widget.orders.length} saved',
                  ),
                  key: const ValueKey('journey-downloads-saved'),
                  style: const TextStyle(
                    fontSize: 14,
                    fontWeight: FontWeight.w600,
                  ),
                ),
              ),
              TextButton(
                onPressed: _busy
                    ? null
                    : () => setState(() {
                        _message = null;
                        if (all) {
                          _selected.clear();
                        } else {
                          _selected.addAll(widget.orders);
                        }
                      }),
                child: Text(
                  all
                      ? _text('إلغاء التحديد', 'Clear')
                      : _text('تحديد الكل', 'Select all'),
                ),
              ),
            ],
          ),
          if (_busy)
            LinearProgressIndicator(
              minHeight: 4,
              borderRadius: BorderRadius.circular(2),
              color: tint.foreground,
              backgroundColor: tint.background,
            ),
          Expanded(
            child: ListView(
              children: [
                for (final order in widget.orders)
                  CheckboxListTile(
                    contentPadding: EdgeInsets.zero,
                    secondary: MadarRowIcon(
                      _saved.contains(order)
                          ? Icons.check_rounded
                          : Icons.menu_book_rounded,
                      category: _saved.contains(order)
                          ? MadarCategory.quran
                          : null,
                    ),
                    title: Text(widget.label(context, order).title),
                    subtitle: _saved.contains(order)
                        ? Text(_text('النص محفوظ', 'Text saved'))
                        : Text(widget.label(context, order).range),
                    value: _selected.contains(order),
                    onChanged: _busy
                        ? null
                        : (selected) => setState(() {
                            _message = null;
                            if (selected == true) {
                              _selected.add(order);
                            } else {
                              _selected.remove(order);
                            }
                          }),
                  ),
              ],
            ),
          ),
          SwitchListTile(
            contentPadding: EdgeInsets.zero,
            title: Text(
              _text('مع التلاوة والوسائط', 'With recitation and media'),
            ),
            subtitle: Text(
              _text('اتركه مغلقًا للنصوص فقط', 'Leave off for text only'),
            ),
            value: _includeMedia,
            onChanged: _busy
                ? null
                : (value) => setState(() {
                    _includeMedia = value;
                    _message = null;
                  }),
          ),
          if (_message case final String message)
            Semantics(liveRegion: true, child: Text(message)),
          const SizedBox(height: 8),
          FilledButton.icon(
            style: FilledButton.styleFrom(
              minimumSize: const Size.fromHeight(50),
            ),
            onPressed: _busy || _selected.isEmpty
                ? null
                : () => _run(_download),
            icon: const Icon(Icons.download_rounded),
            label: Text(_text('تنزيل', 'Download')),
          ),
          if (_selected.intersection(_saved).isNotEmpty)
            TextButton(
              onPressed: _busy ? null : () => _run(_remove),
              child: Text(_text('إزالة النصوص المحفوظة', 'Remove saved text')),
            ),
          const SizedBox(height: 12),
        ],
      ),
    );
  }
}
