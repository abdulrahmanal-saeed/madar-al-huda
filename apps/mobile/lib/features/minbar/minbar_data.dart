import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../core/content/managed_library.dart';
import '../../core/storage/storage_providers.dart';

const minbarPreview = bool.fromEnvironment('MADAR_MINBAR_PREVIEW');
const minbarKey = 'minbar.preferences.v1';

enum Pulpit {
  egypt(
    'eg',
    'وزارة الأوقاف المصرية',
    'Egyptian Ministry of Awqaf',
    'awkafonline.gov.eg',
  ),
  makkah('makkah', 'المسجد الحرام', 'Grand Mosque', 'haramain.prh.gov.sa'),
  madinah(
    'madinah',
    'المسجد النبوي',
    'Prophet’s Mosque',
    'haramain.prh.gov.sa',
  ),
  emirates('ae', 'أوقاف الإمارات', 'UAE Awqaf', 'www.awqaf.gov.ae');

  const Pulpit(this.code, this.ar, this.en, this.host);
  final String code, ar, en, host;
  String nameFor(bool arabic) => arabic ? ar : en;
}

DateTime sermonFriday(DateTime today) {
  final delta = today.weekday == DateTime.thursday
      ? 1
      : -((today.weekday - DateTime.friday) % 7);
  return DateTime(today.year, today.month, today.day + delta);
}

class Sermon {
  const Sermon(
    this.source,
    this.date,
    this.title,
    this.first,
    this.second, {
    this.link,
    this.preacher = '',
  });
  final Pulpit source;
  final DateTime date;
  final String title, first, second, preacher;
  final Uri? link;
  String get id => '${source.code}-${date.toIso8601String().split('T').first}';

  static List<Sermon> published(Object? rows) {
    final result = <String, Sermon>{};
    if (rows is List) {
      for (final row in rows) {
        if (row case {
          'status': 'published',
          'source': final String code,
          'friday': final String stamp,
          'title': final String title,
          'url': final String url,
          'first_part': final String first,
          'second_part': final String second,
        }) {
          final source = Pulpit.values.where((s) => s.code == code).firstOrNull;
          final date = DateTime.tryParse(stamp);
          final uri = Uri.tryParse(url);
          if (source == null ||
              date == null ||
              date.weekday != DateTime.friday ||
              stamp != date.toIso8601String().split('T').first ||
              uri == null ||
              uri.scheme != 'https' ||
              uri.userInfo.isNotEmpty ||
              uri.host != source.host ||
              title.trim().isEmpty ||
              first.trim().isEmpty != second.trim().isEmpty) {
            continue;
          }
          final speaker = row['preacher'];
          final item = Sermon(
            source,
            date,
            title,
            first,
            second,
            link: uri,
            preacher: speaker is String ? speaker : '',
          );
          result[item.id] = item;
        }
      }
    }
    return result.values.toList()..sort((a, b) => b.date.compareTo(a.date));
  }
}

List<Sermon> minbarSamples(DateTime now) {
  final date = sermonFriday(now);
  const titles = [
    'الكلمة الطيبة وأثرها في القلوب',
    'مفاتيح الطمأنينة',
    'الرفق في حياة المسلم',
    'الأمانة في العمل',
    'صلة الرحم',
    'حق الجار',
    'شكر النعم',
    'حفظ اللسان',
  ];
  const excerpts = [
    'قد تمرّ كلمة على لسانك في لحظة، وتبقى في قلب من سمعها أعوامًا. فكم من إنسان أثقله الهمّ، فخفّف عنه أخوه بكلمة صادقة، وكم من صغير شجّعته كلمة حتى وثق بنفسه.',
    'حين تزدحم علينا مشاغل اليوم، فلنترك لأنفسنا وقتًا نهدأ فيه ونذكر الله، ونشكر ما بين أيدينا من نعم.',
    'يظهر الرفق في بيوتنا حين نصغي إلى أبنائنا قبل أن نعاتبهم، ونعلّمهم بلطف حين يخطئون.',
    'من الأمانة أن تتقن ما عُهد إليك، وأن تحفظ وقت الناس وحقوقهم.',
    'كم من قريب ينتظر منا مكالمة قصيرة نسأل فيها عن حاله.',
    'قد يحتاج جارك إلى من يسأل عنه في مرضه أو يعينه في شؤون يومه.',
    'لنتأمل النعم التي نألفها كل يوم ونشكر الله عليها بحسن استعمالها.',
    'قبل أن ننقل خبرًا لنسأل أنفسنا عن صحته وأثره في الناس.',
  ];
  return [
    for (var i = 0; i < titles.length; i++)
      Sermon(
        Pulpit.values[i % 4],
        DateTime(date.year, date.month, date.day - 7 * (i ~/ 4)),
        titles[i],
        'الحمد لله رب العالمين، والصلاة والسلام على سيدنا محمد، وعلى آله وصحبه أجمعين.\n\nأيها الأحبة، ${excerpts[i]}',
        i == 0
            ? 'فلنبدأ اليوم بأهل بيوتنا، بكلمة شكر على جهد نراه، واعتذار عن كلمة آلمت، ودعوة صادقة لمن نحب.'
            : 'فلنختر عملًا صالحًا نبدأ به اليوم، ولنجعل لنا منه نصيبًا في كل أسبوع.',
      ),
  ];
}

final sermonsProvider = Provider.autoDispose<List<Sermon>>((ref) {
  if (minbarPreview) return minbarSamples(DateTime.now());
  final lib = ref.watch(managedLibraryProvider).asData?.value?['library'];
  return Sermon.published(lib is Map ? lib['minbar'] : null);
});

typedef MinbarPrefs = ({
  Pulpit source,
  Set<String> saved,
  int size,
  bool? night,
});
final minbarPrefs = NotifierProvider<MinbarController, MinbarPrefs>(
  MinbarController.new,
);

class MinbarController extends Notifier<MinbarPrefs> {
  @override
  MinbarPrefs build() {
    final raw = ref.watch(keyValueStoreProvider).getString(minbarKey);
    try {
      final data = jsonDecode(raw ?? '{}') as Map<String, Object?>;
      return (
        source: Pulpit.values.firstWhere(
          (s) => s.code == data['source'],
          orElse: () => Pulpit.egypt,
        ),
        saved: (data['saved'] as List? ?? []).whereType<String>().toSet(),
        size: ((data['size'] as int?) ?? 22).clamp(16, 32),
        night: data['night'] as bool?,
      );
    } on Object {
      return (source: Pulpit.egypt, saved: <String>{}, size: 22, night: null);
    }
  }

  Future<void> update({
    Pulpit? source,
    String? toggle,
    int? size,
    bool? night,
  }) async {
    final saved = {...state.saved};
    if (toggle != null && !saved.remove(toggle)) saved.add(toggle);
    state = (
      source: source ?? state.source,
      saved: saved,
      size: (size ?? state.size).clamp(16, 32),
      night: night ?? state.night,
    );
    await ref
        .read(keyValueStoreProvider)
        .setString(
          minbarKey,
          jsonEncode({
            'source': state.source.code,
            'saved': saved.toList(),
            'size': state.size,
            'night': state.night,
          }),
        );
  }
}
