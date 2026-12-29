import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../core/localization/civil_hijri_date.dart';
import '../../core/localization/search_text.dart';
import '../../core/routing/app_routes.dart';
import '../../core/theme/app_theme.dart';
import 'minbar_data.dart';

bool _ar(BuildContext c) => Localizations.localeOf(c).languageCode == 'ar';
String _date(BuildContext c, Sermon s) =>
    DateFormat.yMMMMd(_ar(c) ? 'ar' : 'en').format(s.date);

List<Sermon> _week(List<Sermon> all, DateTime now, Pulpit source) {
  final friday = sermonFriday(now);
  final items = all.where((s) => s.date == friday).toList();
  return [
    ...items.where((s) => s.source == source),
    ...items.where((s) => s.source != source),
  ];
}

class MinbarHomeCard extends ConsumerWidget {
  const MinbarHomeCard({required this.now, super.key});
  final DateTime now;
  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (!minbarPreview && now.weekday != 4 && now.weekday != 5) {
      return const SizedBox.shrink();
    }
    final s = _week(
      ref.watch(sermonsProvider),
      now,
      ref.watch(minbarPrefs).source,
    ).firstOrNull;

    final ar = _ar(context);
    return Padding(
      padding: const EdgeInsets.only(top: 14),
      child: Material(
        color: const Color(0xfffff3da),
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(19),
          side: const BorderSide(color: Color(0xffefdbb3)),
        ),
        clipBehavior: Clip.antiAlias,
        child: InkWell(
          key: const Key('minbar-home'),
          onTap: () => context.push(AppRoutes.minbar),
          child: Padding(
            padding: const EdgeInsets.all(12),
            child: Row(
              children: [
                const _Art(),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        s == null
                            ? (ar ? 'منبر الجمعة' : 'Friday sermons')
                            : '${ar ? "خطبة الجمعة" : "Friday sermon"} — ${s.source.nameFor(ar)}',
                        style: const TextStyle(
                          fontSize: 13,
                          color: Color(0xff79501c),
                          fontWeight: FontWeight.w600,
                        ),
                      ),
                      Text(
                        s?.title ??
                            (ar
                                ? 'تصفّح الخطب والمصادر الرسمية'
                                : 'Browse sermons and official sources'),
                        maxLines: 2,
                        overflow: TextOverflow.ellipsis,
                        style: const TextStyle(
                          fontSize: 17,
                          height: 1.55,
                          fontWeight: FontWeight.bold,
                          color: Color(0xff261951),
                        ),
                      ),
                    ],
                  ),
                ),
                const SizedBox(width: 6),
                const CircleAvatar(
                  radius: 16,
                  backgroundColor: Color(0xaaFFFFFF),
                  child: Icon(Icons.chevron_right, color: Color(0xff432e94)),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

class _Art extends StatelessWidget {
  const _Art({this.big = false, this.tone = 0});
  final bool big;
  final int tone;
  @override
  Widget build(BuildContext context) {
    final art = CustomPaint(
      size: big ? const Size(148, 165) : const Size(55, 60),
      painter: _Sky(tone),
    );
    if (big) return art;
    return ClipRRect(
      borderRadius: const BorderRadius.vertical(
        top: Radius.circular(32),
        bottom: Radius.circular(9),
      ),
      child: ColoredBox(
        color: const [
          Color(0xff7862ba),
          Color(0xffeac487),
          Color(0xffa9dace),
          Color(0xffbcc9f5),
        ][tone],
        child: art,
      ),
    );
  }
}

class _Sky extends CustomPainter {
  const _Sky(this.tone);
  final int tone;
  @override
  void paint(Canvas c, Size size) {
    c.scale(size.width / 160, size.height / 175);
    final p = Paint()..color = const Color(0xffffdda1);
    c.drawCircle(const Offset(54, 99), 46, p);
    for (final v in const [
      Offset(54, 24),
      Offset(94, 43),
      Offset(74, 10),
      Offset(36, 46),
    ]) {
      c.drawOval(Rect.fromCenter(center: v, width: 2, height: 10), p);
      c.drawOval(Rect.fromCenter(center: v, width: 8, height: 2), p);
    }
    void tower(double x, double y) {
      c.drawPath(
        Path()
          ..moveTo(x - 5, 175)
          ..lineTo(x - 5, y + 31)
          ..lineTo(x - 8, y + 24)
          ..lineTo(x - 4, y + 24)
          ..lineTo(x - 4, y + 13)
          ..lineTo(x, y)
          ..lineTo(x + 4, y + 13)
          ..lineTo(x + 4, y + 24)
          ..lineTo(x + 8, y + 24)
          ..lineTo(x + 5, y + 31)
          ..lineTo(x + 5, 175)
          ..close(),
        p,
      );
    }

    p.color = const Color(0xff917ebf);
    tower(108, 55);
    c.drawCircle(const Offset(109, 155), 34, p);
    p.color = const [
      Color(0xff211955),
      Color(0xff634427),
      Color(0xff165448),
      Color(0xff374578),
    ][tone];
    tower(19, 11);
    tower(130, 95);
    c.drawPath(
      Path()
        ..moveTo(0, 175)
        ..lineTo(0, 139)
        ..lineTo(38, 139)
        ..lineTo(38, 120)
        ..cubicTo(31, 94, 60, 90, 69, 72)
        ..cubicTo(78, 90, 107, 94, 101, 120)
        ..lineTo(101, 140)
        ..lineTo(130, 140)
        ..lineTo(160, 175)
        ..close(),
      p,
    );
    c.drawRect(const Rect.fromLTWH(68, 61, 2, 17), p);
    c.drawCircle(const Offset(69, 60), 6, p);
    p.color = const Color(0xffffdda1);
    c.drawCircle(const Offset(71, 58), 5, p);
    c.drawRect(const Rect.fromLTWH(37, 121, 65, 2), p);
    for (double x = 47; x < 99; x += 15) {
      c.drawPath(
        Path()
          ..moveTo(x - 3, 148)
          ..lineTo(x - 3, 136)
          ..lineTo(x, 131)
          ..lineTo(x + 3, 136)
          ..lineTo(x + 3, 148)
          ..close(),
        p,
      );
    }
  }

  @override
  bool shouldRepaint(_Sky old) => tone != old.tone;
}

class MinbarScreen extends ConsumerStatefulWidget {
  const MinbarScreen({required this.path, super.key});
  final String path;
  @override
  ConsumerState<MinbarScreen> createState() => _MinbarState();
}

class _MinbarState extends ConsumerState<MinbarScreen> {
  int tab = 0;
  String search = '';
  @override
  Widget build(BuildContext context) {
    final ar = _ar(context), colors = Theme.of(context).colorScheme;
    final all = ref.watch(sermonsProvider);
    final prefs = ref.watch(minbarPrefs);
    final now = DateTime.now();
    final week = _week(all, now, prefs.source);
    final item = week.firstOrNull;
    final rows = tab == 0
        ? week.skip(1)
        : all.where(
            (s) => tab == 2
                ? prefs.saved.contains(s.id)
                : (search.isEmpty
                      ? s.date.isBefore(sermonFriday(now))
                      : normalizeSearch(
                          '${s.title} ${s.source.nameFor(ar)} ${s.preacher} ${s.first} ${s.second}',
                        ).contains(normalizeSearch(search))),
          );
    final labels = ar
        ? ['هذا الأسبوع', 'الأرشيف', 'المحفوظات']
        : ['This week', 'Archive', 'Saved'];
    void open(Sermon s) => context.push('${widget.path}/${s.id}');
    return Scaffold(
      appBar: AppBar(
        title: Text(ar ? 'منبر الجمعة' : 'Friday sermons'),
        actions: [
          if (tab != 1)
            IconButton(
              tooltip: ar ? 'بحث' : 'Search',
              onPressed: () => setState(() => tab = 1),
              icon: const Icon(Icons.search),
            ),
        ],
      ),
      body: SafeArea(
        top: false,
        child: Center(
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 680),
            child: Column(
              children: [
                Padding(
                  padding: const EdgeInsets.fromLTRB(18, 6, 18, 14),
                  child: DecoratedBox(
                    decoration: BoxDecoration(
                      color: colors.primaryContainer,
                      borderRadius: BorderRadius.circular(16),
                    ),
                    child: Padding(
                      padding: const EdgeInsets.all(4),
                      child: Row(
                        children: [
                          for (int i = 0; i < 3; i++)
                            Expanded(
                              child: Semantics(
                                selected: i == tab,
                                child: Material(
                                  color: i == tab
                                      ? colors.surface
                                      : Colors.transparent,
                                  borderRadius: BorderRadius.circular(13),
                                  child: InkWell(
                                    borderRadius: BorderRadius.circular(13),
                                    onTap: () => setState(() {
                                      tab = i;
                                      search = '';
                                    }),
                                    child: Padding(
                                      padding: const EdgeInsets.symmetric(
                                        vertical: 12,
                                      ),
                                      child: Text(
                                        labels[i],
                                        textAlign: TextAlign.center,
                                        style: TextStyle(
                                          color: i == tab
                                              ? colors.primary
                                              : colors.onSurface,
                                          fontWeight: FontWeight.bold,
                                          fontSize: 14,
                                        ),
                                      ),
                                    ),
                                  ),
                                ),
                              ),
                            ),
                        ],
                      ),
                    ),
                  ),
                ),
                Expanded(
                  child: ListView(
                    key: PageStorageKey('minbar-$tab'),
                    padding: const EdgeInsets.fromLTRB(18, 0, 18, 24),
                    children: [
                      if (tab == 1)
                        Padding(
                          padding: const EdgeInsets.only(bottom: 14),
                          child: TextField(
                            onChanged: (value) =>
                                setState(() => search = value),
                            decoration: InputDecoration(
                              prefixIcon: const Icon(Icons.search),
                              hintText: ar
                                  ? 'ابحث في الخطب والمصادر'
                                  : 'Search sermons and sources',
                            ),
                          ),
                        ),
                      if (tab == 0 && item != null) ...[
                        DecoratedBox(
                          decoration: BoxDecoration(
                            borderRadius: BorderRadius.circular(23),
                            gradient: const LinearGradient(
                              colors: [
                                Color(0xff7963b6),
                                Color(0xff3c2e86),
                                Color(0xff291e61),
                              ],
                            ),
                          ),
                          child: ClipRRect(
                            borderRadius: BorderRadius.circular(23),
                            child: Stack(
                              children: [
                                const Positioned(
                                  left: 0,
                                  bottom: 0,
                                  child: _Art(big: true),
                                ),
                                Padding(
                                  padding: const EdgeInsets.fromLTRB(
                                    18,
                                    18,
                                    18,
                                    18,
                                  ),
                                  child: Align(
                                    alignment: Alignment.centerRight,
                                    child: FractionallySizedBox(
                                      widthFactor: .7,
                                      child: Column(
                                        crossAxisAlignment:
                                            CrossAxisAlignment.end,
                                        textDirection: TextDirection.ltr,
                                        children: [
                                          Text(
                                            ar
                                                ? '✧  خطبة الأسبوع'
                                                : '✧  This week',
                                            style: const TextStyle(
                                              color: Color(0xffffdfa8),
                                              fontWeight: FontWeight.bold,
                                            ),
                                          ),
                                          const SizedBox(height: 8),
                                          Text(
                                            item.title,
                                            textDirection: TextDirection.rtl,
                                            style: const TextStyle(
                                              color: Colors.white,
                                              fontFamily: 'Amiri',
                                              fontSize: 27,
                                              height: 1.5,
                                              fontWeight: FontWeight.bold,
                                            ),
                                          ),
                                          Text(
                                            _date(context, item),
                                            style: const TextStyle(
                                              color: Color(0xffeee8ff),
                                              fontSize: 13,
                                            ),
                                          ),
                                          const SizedBox(height: 14),
                                          FilledButton.icon(
                                            style: FilledButton.styleFrom(
                                              backgroundColor: const Color(
                                                0xfff2d5a2,
                                              ),
                                              foregroundColor: const Color(
                                                0xff211750,
                                              ),
                                            ),
                                            onPressed: () => open(item),
                                            icon: const Icon(
                                              Icons.menu_book_outlined,
                                            ),
                                            label: Text(
                                              item.first.isEmpty
                                                  ? (ar
                                                        ? 'تفاصيل الخطبة'
                                                        : 'Details')
                                                  : (ar
                                                        ? 'اقرأ الخطبة'
                                                        : 'Read sermon'),
                                            ),
                                          ),
                                        ],
                                      ),
                                    ),
                                  ),
                                ),
                              ],
                            ),
                          ),
                        ),
                        Align(
                          alignment: AlignmentDirectional.centerStart,
                          child: TextButton(
                            onPressed: () => _choose(context, week, ar),
                            child: Row(
                              mainAxisSize: MainAxisSize.min,
                              children: [
                                Flexible(child: Text(item.source.nameFor(ar))),
                                const Icon(Icons.expand_more),
                              ],
                            ),
                          ),
                        ),
                        if (rows.isNotEmpty)
                          Padding(
                            padding: const EdgeInsets.symmetric(vertical: 10),
                            child: Text(
                              ar ? 'منابر أخرى هذا الأسبوع' : 'More this week',
                              style: Theme.of(context).textTheme.titleMedium,
                            ),
                          ),
                      ],
                      if (rows.isNotEmpty)
                        Material(
                          color: colors.surfaceContainerLowest,
                          borderRadius: BorderRadius.circular(22),
                          child: Column(
                            children: [
                              for (final s in rows)
                                ListTile(
                                  contentPadding:
                                      const EdgeInsetsDirectional.only(
                                        start: 10,
                                        end: 3,
                                      ),
                                  minVerticalPadding: 13,
                                  leading: _Art(tone: s.source.index),
                                  title: Text(
                                    s.title,
                                    textDirection: TextDirection.rtl,
                                    style: const TextStyle(
                                      fontWeight: FontWeight.bold,
                                    ),
                                  ),
                                  subtitle: Text(
                                    [
                                      s.source.nameFor(ar),
                                      if (tab != 0) _date(context, s),
                                    ].join(' — '),
                                  ),
                                  trailing: _Mark(s),
                                  onTap: () => open(s),
                                ),
                            ],
                          ),
                        ),
                      if (rows.isEmpty && (tab != 0 || item == null))
                        Padding(
                          padding: const EdgeInsets.symmetric(vertical: 38),
                          child: Text(
                            tab == 2
                                ? (ar
                                      ? 'احفظ خطبة لتظهر هنا.'
                                      : 'Bookmark sermons to find them here.')
                                : tab == 1
                                ? (ar
                                      ? 'لا توجد خطب مطابقة.'
                                      : 'No matching sermons.')
                                : (ar
                                      ? 'لم تُنشر خطبة هذا الأسبوع بعد.'
                                      : 'No sermon published for this week yet.'),
                            textAlign: TextAlign.center,
                          ),
                        ),
                      if (tab == 0)
                        Material(
                          color: colors.surfaceContainerLowest,
                          borderRadius: BorderRadius.circular(20),
                          child: Column(
                            children: [
                              for (final source in Pulpit.values.where(
                                (src) => week.every((row) => row.source != src),
                              ))
                                ListTile(
                                  leading: _Art(tone: source.index),
                                  title: Text(source.nameFor(ar)),
                                  subtitle: Text(
                                    ar ? 'المصدر الرسمي' : 'Official source',
                                  ),
                                  trailing: const Icon(Icons.open_in_new),
                                  onTap: () async {
                                    final path = switch (source) {
                                      Pulpit.egypt => '/friday-sermon',
                                      Pulpit.emirates => '/khutba-archive',
                                      _ => '/ar/speeches',
                                    };
                                    final ok = await launchUrl(
                                      Uri.https(source.host, path),
                                    );
                                    if (!ok && context.mounted) {
                                      ScaffoldMessenger.of(context)
                                          .showSnackBar(
                                            SnackBar(
                                              content: Text(
                                                ar
                                                    ? 'تعذّر فتح المصدر'
                                                    : 'Could not open source',
                                              ),
                                            ),
                                          );
                                    }
                                  },
                                ),
                            ],
                          ),
                        ),
                      if (minbarPreview)
                        Text(
                          ar
                              ? 'معاينة بتجارب قراءة غير رسمية'
                              : 'Preview with sample text',
                          textAlign: TextAlign.center,
                          style: Theme.of(context).textTheme.bodySmall,
                        ),
                    ],
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }

  Future<void> _choose(BuildContext context, List<Sermon> week, bool ar) async {
    final choice = await showModalBottomSheet<Pulpit>(
      context: context,
      useSafeArea: true,
      builder: (c) => SafeArea(
        child: ListView(
          shrinkWrap: true,
          children: [
            ListTile(title: Text(ar ? 'اختر مصدر الخطبة' : 'Select a source')),
            for (final s in week)
              ListTile(
                title: Text(s.source.nameFor(ar)),
                trailing: s == week.first ? const Icon(Icons.check) : null,
                onTap: () => Navigator.pop(c, s.source),
              ),
          ],
        ),
      ),
    );
    if (mounted && choice != null) {
      await ref.read(minbarPrefs.notifier).update(source: choice);
    }
  }
}

class _Mark extends ConsumerWidget {
  const _Mark(this.item);
  final Sermon item;
  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final marked = ref.watch(minbarPrefs).saved.contains(item.id);
    return IconButton(
      tooltip: marked
          ? (_ar(context) ? 'إلغاء الحفظ' : 'Remove bookmark')
          : (_ar(context) ? 'حفظ' : 'Save'),
      onPressed: () => ref.read(minbarPrefs.notifier).update(toggle: item.id),
      icon: Icon(
        marked ? Icons.bookmark : Icons.bookmark_border,
        color: Theme.of(context).colorScheme.primary,
      ),
    );
  }
}

class SermonReader extends ConsumerWidget {
  const SermonReader({required this.id, super.key});
  final String id;
  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final item = ref
        .watch(sermonsProvider)
        .where((s) => s.id == id)
        .firstOrNull;
    final ar = _ar(context);
    if (item == null) {
      return Scaffold(
        appBar: AppBar(),
        body: Center(
          child: Text(ar ? 'الخطبة غير متاحة' : 'Sermon unavailable'),
        ),
      );
    }
    final prefs = ref.watch(minbarPrefs);
    final edit = ref.read(minbarPrefs.notifier);
    final dark =
        prefs.night ?? (Theme.of(context).brightness == Brightness.dark);
    final scheme = ColorScheme.fromSeed(
      seedColor: const Color(0xff432e94),
      brightness: dark ? Brightness.dark : Brightness.light,
    );
    final theme = Theme.of(context)
        .copyWith(colorScheme: scheme, scaffoldBackgroundColor: scheme.surface);
    final lang = ar ? 'ar' : 'en';
    return Theme(
      data: theme,
      child: Scaffold(
        appBar: AppBar(
          backgroundColor: scheme.surface,
          foregroundColor: scheme.onSurface,
          title: Text(
            ar ? 'قراءة الخطبة' : 'Read sermon',
            style: TextStyle(color: scheme.onSurface),
          ),
          actions: [_Mark(item)],
        ),
        body: SafeArea(
          child: Center(
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 690),
              child: ListView(
                padding: const EdgeInsets.all(16),
                children: [
                  Container(
                    padding: const EdgeInsets.all(18),
                    decoration: BoxDecoration(
                      color: scheme.surfaceContainerLowest,
                      borderRadius: BorderRadius.circular(22),
                    ),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        Text(
                          item.title,
                          textDirection: TextDirection.rtl,
                          style: TextStyle(
                            fontFamily: 'Amiri',
                            fontSize: 27,
                            color: scheme.primary,
                            fontWeight: FontWeight.bold,
                          ),
                        ),
                        Text(
                          [
                            item.source.nameFor(ar),
                            if (item.preacher.isNotEmpty) item.preacher,
                            _date(context, item),
                            ?civilHijriDate(item.date, lang),
                          ].join(' — '),
                          style: TextStyle(color: scheme.onSurfaceVariant),
                        ),
                        const Divider(),
                        Row(
                          children: [
                            IconButton(
                              tooltip: ar ? 'تصغير الخط' : 'Smaller',
                              onPressed: prefs.size == 16
                                  ? null
                                  : () => edit.update(size: prefs.size - 2),
                              icon: Icon(Icons.remove, color: scheme.primary),
                            ),
                            Expanded(
                              child: Text(
                                ar ? 'حجم الخط' : 'Font size',
                                textAlign: TextAlign.center,
                                style: TextStyle(color: scheme.onSurface),
                              ),
                            ),
                            IconButton(
                              tooltip: ar ? 'تكبير الخط' : 'Larger',
                              onPressed: prefs.size == 32
                                  ? null
                                  : () => edit.update(size: prefs.size + 2),
                              icon: Icon(Icons.add, color: scheme.primary),
                            ),
                            IconButton(
                              tooltip: ar ? 'وضع القراءة' : 'Reading theme',
                              onPressed: () => edit.update(night: !dark),
                              icon: Icon(
                                dark
                                    ? Icons.light_mode_outlined
                                    : Icons.dark_mode_outlined,
                                color: scheme.primary,
                              ),
                            ),
                          ],
                        ),
                        const Divider(),
                        if (minbarPreview)
                          Text(
                            ar ? 'نص تجريبي للمعاينة فقط' : 'Sample text only',
                            style: TextStyle(color: scheme.onSurfaceVariant),
                          ),
                        if (item.first.isNotEmpty)
                          for (final part in [
                            ('الخطبة الأولى', item.first),
                            ('الخطبة الثانية', item.second),
                          ]) ...[
                            const SizedBox(height: 14),
                            Text(
                              part.$1,
                              textDirection: TextDirection.rtl,
                              style: TextStyle(
                                fontWeight: FontWeight.bold,
                                color: scheme.primary,
                                fontSize: 18,
                              ),
                            ),
                            SelectableText(
                              part.$2,
                              textDirection: TextDirection.rtl,
                              style: TextStyle(
                                fontFamily: AppTheme.readingFontFamily,
                                fontSize: prefs.size.toDouble(),
                                height: 1.92,
                                color: scheme.onSurface,
                              ),
                            ),
                          ],
                        if (item.link case final link?) ...[
                          TextButton.icon(
                            onPressed: () async {
                              if (!await launchUrl(link) && context.mounted) {
                                ScaffoldMessenger.of(context).showSnackBar(
                                  SnackBar(
                                    content: Text(
                                      ar
                                          ? 'تعذّر فتح المصدر'
                                          : 'Could not open source',
                                    ),
                                  ),
                                );
                              }
                            },
                            icon: const Icon(Icons.open_in_new),
                            label: Text(
                              ar ? 'المصدر الرسمي' : 'Official source',
                            ),
                          ),
                          TextButton.icon(
                            onPressed: () => Clipboard.setData(
                              ClipboardData(text: link.toString()),
                            ),
                            icon: const Icon(Icons.copy),
                            label: Text(ar ? 'نسخ رابط الخطبة' : 'Copy link'),
                          ),
                        ],
                      ],
                    ),
                  ),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}
