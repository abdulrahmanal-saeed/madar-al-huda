import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../data/journey_downloads.dart';
import '../data/journey_offline.dart';
import '../data/journey_repository.dart';
import 'journey_design.dart';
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
  JourneyDownloadPlan? _plan;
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

  Future<void> _prepare() async {
    final plan = await JourneyDownloadPlan.prepare(
      ref.read(journeyRepositoryProvider),
      _storage,
      _selected.map(widget.query),
      language: Localizations.localeOf(context).languageCode,
      includeMedia: _includeMedia,
    );
    if (mounted) _plan = plan;
  }

  Future<void> _save(JourneyDownloadPlan plan) async {
    final failures = await plan.save(_storage);
    if (!mounted) return;
    _plan = null;
    _message = failures == 0
        ? _text('تم تنزيل الملفات المحددة.', 'Selected files downloaded.')
        : _text(
            'تعذّر تنزيل $failures من الملفات. اختر مراجعة الحجم لإعادة محاولة تنزيلها.',
            '$failures files could not be downloaded. Review the size to retry them.',
          );
  }

  Future<void> _remove() async {
    final storage = _storage;
    for (final order in _selected.intersection(_saved)) {
      await storage.remove(order);
    }
    if (mounted) _plan = null;
  }

  @override
  Widget build(BuildContext context) {
    final plan = _plan;
    final theme = Theme.of(context);
    final accent = journeyAccent(context);
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 16),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            _text('بدون إنترنت', 'Offline'),
            style: theme.textTheme.titleLarge?.copyWith(
              fontWeight: FontWeight.w800,
            ),
          ),
          const SizedBox(height: 10),
          JourneySurface(
            padding: 14,
            child: Row(
              children: [
                Icon(Icons.download_done_outlined, color: accent),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        _text(
                          'محفوظ ${journeyNumber(context, _saved.length)} من ${journeyNumber(context, widget.orders.length)}',
                          '${_saved.length} of ${widget.orders.length} saved',
                        ),
                        key: const ValueKey('journey-downloads-saved'),
                        style: theme.textTheme.titleSmall?.copyWith(
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                      Text(
                        _text(
                          'اختر الوحدات، وراجع الحجم قبل التنزيل.',
                          'Pick units and review the size before downloading.',
                        ),
                        style: theme.textTheme.bodySmall,
                      ),
                    ],
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(height: 6),
          if (_busy) const LinearProgressIndicator(),
          Expanded(
            child: ListView(
              children: [
                for (final order in widget.orders)
                  CheckboxListTile(
                    secondary: Icon(
                      _saved.contains(order)
                          ? Icons.check_circle
                          : Icons.download_outlined,
                      color: _saved.contains(order) ? accent : null,
                    ),
                    title: Text(widget.label(context, order).title),
                    subtitle: _saved.contains(order)
                        ? Text(_text('النص محفوظ', 'Text saved'))
                        : Text(widget.label(context, order).range),
                    value: _selected.contains(order),
                    onChanged: _busy
                        ? null
                        : (selected) => setState(() {
                            _plan = null;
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
            secondary: const Icon(Icons.headphones_outlined),
            title: Text(
              _text('تضمين الوسائط المرخّصة', 'Include licensed media'),
            ),
            subtitle: Text(_text('تأخذ مساحة أكبر', 'Takes more space')),
            value: _includeMedia,
            onChanged: _busy
                ? null
                : (value) => setState(() {
                    _includeMedia = value ?? false;
                    _plan = null;
                    _message = null;
                  }),
          ),
          if (_message case final String message)
            Semantics(liveRegion: true, child: Text(message)),
          if (plan != null)
            Semantics(
              liveRegion: true,
              child: Text(
                _text(
                  '${journeyNumber(context, plan.files)} من الملفات، '
                      '${journeyDownloadSize(plan.bytes)}',
                  '${plan.files} files · ${journeyDownloadSize(plan.bytes)}',
                ),
              ),
            ),
          if (plan != null && plan.unavailable > 0)
            Text(
              _text(
                '${plan.unavailable} من الوحدات غير متاحة للتنزيل الآن.',
                '${plan.unavailable} units are currently unavailable to download.',
              ),
            ),
          Wrap(
            spacing: 8,
            children: [
              if (plan == null)
                FilledButton.tonal(
                  onPressed: _busy || _selected.isEmpty
                      ? null
                      : () => _run(_prepare),
                  child: Text(_text('مراجعة الحجم', 'Review size')),
                )
              else if (plan.files > 0)
                FilledButton(
                  onPressed: _busy ? null : () => _run(() => _save(plan)),
                  child: Text(_text('تنزيل', 'Download')),
                ),
              if (plan != null)
                TextButton(
                  onPressed: _busy ? null : () => setState(() => _plan = null),
                  child: Text(_text('تعديل الاختيار', 'Edit selection')),
                ),
              if (plan == null && _selected.intersection(_saved).isNotEmpty)
                TextButton(
                  onPressed: _busy ? null : () => _run(_remove),
                  child: Text(
                    _text('إزالة النصوص المحفوظة', 'Remove saved text'),
                  ),
                ),
            ],
          ),
        ],
      ),
    );
  }
}
