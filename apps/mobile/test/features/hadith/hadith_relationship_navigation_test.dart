// A relationship opens the EXACT item it names, by its id: not a list the
// reader has to search. Synthetic fixtures only.
import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/features/adhkar/data/adhkar_catalog.dart';
import 'package:madar_al_huda/features/adhkar/presentation/hisn_screen.dart';
import 'package:madar_al_huda/features/adhkar/presentation/merits_screen.dart';
import 'package:madar_al_huda/features/articles/data/article_catalog.dart';
import 'package:madar_al_huda/features/articles/presentation/articles_screen.dart';
import 'package:madar_al_huda/features/fiqh/data/fiqh_catalog.dart';
import 'package:madar_al_huda/features/fiqh/presentation/fiqh_screen.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_app_data.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_repository.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_records.dart';
import 'package:madar_al_huda/features/hadith/presentation/hadith_record_reader.dart';
import 'package:madar_al_huda/features/hadith/presentation/hadith_relationships.dart';
import 'package:madar_al_huda/features/names/names_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';
import 'fakes.dart';

Map<String, Object?> _pair(String ar, String en) => {'ar': ar, 'en': en};

final _library = <String, Object?>{
  'library': {
    'lessons': [
      {
        'id': 'lesson-1',
        'title': _pair('درس اختبار', 'Synthetic lesson'),
        'body': _pair('نص الدرس', 'Lesson body'),
        'questions': [
          {
            'prompt': _pair('سؤال', 'Quiz prompt one'),
            'choices': [_pair('أ', 'Choice A'), _pair('ب', 'Choice B')],
            'answer': 0,
          },
        ],
      },
    ],
    'names': [
      {
        'id': 'name-1',
        'number': 1,
        'title': _pair('الرحمن', 'Ar-Rahman'),
        'body': _pair('معنى الاسم', 'Meaning of the name'),
      },
    ],
  },
};

ArticleCatalog _articles() => ArticleCatalog.decode({
  'schemaVersion': 1,
  'kind': 'published_articles',
  'contentVersion': 'synthetic',
  'categories': [
    {
      'id': 'heart',
      'title': _pair('القلب', 'Heart'),
      'visible': true,
      'order': 0,
    },
  ],
  'articles': [
    {
      'id': 'article-1',
      'categoryId': 'heart',
      'title': _pair('مقال اختبار', 'Synthetic article'),
      'body': _pair('نص اختبار', 'Synthetic article body'),
      'references': _pair('مرجع', 'Ref'),
      'status': 'published',
      'sharePage': true,
      'order': 0,
    },
  ],
});

FiqhCatalog _fiqh() => FiqhCatalog.decode({
  'schemaVersion': 1,
  'kind': 'published_fiqh',
  'disclaimer': _pair('اختبار', 'Synthetic data only'),
  'categories': [
    {'id': 'prayer', 'title': _pair('الصلاة', 'Prayer')},
  ],
  'issues': [
    {
      'id': 'issue-1',
      'slug': 'issue-1',
      'number': 'FIQH-1',
      'categoryId': 'prayer',
      'revision': 1,
      'status': 'published',
      'title': _pair('مسألة', 'A synthetic issue'),
      'summary': _pair('ملخص', 'Summary'),
      'positions': {
        for (final school in fiqhSchools)
          school: {'ruling': _pair('قول', 'Ruling $school')},
      },
      'evidence': <Object?>[],
    },
  ],
});

class _Repo extends FakeHadithRepository {
  _Repo(this.relations);
  final List<HadithRelationship> relations;

  @override
  Future<HadithRecord?> hadith(String stableId) async => HadithRecord(
    stableId: stableId,
    packageId: 'test-book',
    text: const LocalizedText(ar: 'نص', en: 'Record text'),
    relationships: relations,
  );
}

HadithRelationship _rel(
  HadithTargetType type,
  String id, {
  HadithRelationType relation = HadithRelationType.thematic,
}) => HadithRelationship(
  id: 'rel-${type.index.toRadixString(16).padLeft(24, '0')}',
  hadithId: 'mh:nav',
  targetType: type,
  targetId: id,
  relationType: relation,
  description: LocalizedText(en: 'Link to ${type.wire}'),
);

Future<void> _open(
  WidgetTester tester,
  HadithRelationship relation, {
  AdhkarCatalog? adhkar,
}) async {
  await pumpMadarApp(
    tester,
    initialLocation: AppRoutes.hadith,
    managedLibrary: _library,
    articleCatalog: _articles(),
    fiqhCatalog: _fiqh(),
    adhkarCatalog: adhkar,
    additionalOverrides: [
      hadithRepositoryProvider.overrideWith((_) => _Repo([relation])),
      hadithProgressStoreProvider.overrideWith((_) => FakeProgressStore()),
      hadithPackagesProvider.overrideWith((_) => FakePackages()),
    ],
  );
  final context = tester.element(find.byType(Scaffold).first);
  Navigator.of(context).push(
    MaterialPageRoute<void>(
      builder: (_) =>
          HadithRecordReaderScreen(items: [(stableId: 'mh:nav', number: null)]),
    ),
  );
  await tester.pumpAndSettle();
  final tile = find.byKey(Key('hadith-relation-${relation.id}'));
  await tester.scrollUntilVisible(
    tile,
    300,
    scrollable: find
        .descendant(
          of: find.byType(HadithRecordView),
          matching: find.byType(Scrollable),
        )
        .first,
  );
  await tester.tap(tile);
  await tester.pumpAndSettle();
}

void main() {
  late AdhkarCatalog adhkar;

  setUpAll(() {
    adhkar = AdhkarCatalog.fromJson(
      jsonDecode(File('assets/adhkar/catalog.json').readAsStringSync())
          as Map<String, Object?>,
    );
  });

  testWidgets('an article opens that article', (tester) async {
    await _open(tester, _rel(HadithTargetType.article, 'article-1'));
    expect(find.byType(ArticleDetailScreen), findsOneWidget);
    expect(find.text('Synthetic article'), findsWidgets);
  });

  testWidgets('a lesson opens that lesson; a quiz opens its questions', (
    tester,
  ) async {
    await _open(tester, _rel(HadithTargetType.lesson, 'lesson-1'));
    expect(find.text('Synthetic lesson'), findsWidgets);
    expect(find.text('Start quiz'), findsOneWidget);
    await _open(tester, _rel(HadithTargetType.quiz, 'lesson-1'));
    expect(find.text('Quiz prompt one'), findsOneWidget);
    expect(find.text('Choice A'), findsOneWidget);
  });

  testWidgets('a name of Allah opens that name', (tester) async {
    await _open(tester, _rel(HadithTargetType.nameOfAllah, 'name-1'));
    expect(find.byType(NameDetailScreen), findsOneWidget);
    expect(find.textContaining('Meaning of the name'), findsWidgets);
  });

  testWidgets('a dhikr, a merit and a Hisn topic open exactly', (tester) async {
    final entry = adhkar.groups.first.entries.first;
    await _open(
      tester,
      _rel(HadithTargetType.adhkar, entry.id),
      adhkar: adhkar,
    );
    expect(find.byKey(Key('dhikr-entry-${entry.id}')), findsOneWidget);

    final merit = adhkar.merits.first;
    await _open(tester, _rel(HadithTargetType.merit, merit.id), adhkar: adhkar);
    expect(find.byType(MeritDetailScreen), findsOneWidget);
  });

  testWidgets(
    'a Hisn topic opens by its stable id, whatever happens to the list',
    (tester) async {
      final raw = jsonDecode(
        File('assets/adhkar/catalog.json').readAsStringSync(),
      ) as Map<String, Object?>;
      List<Map<String, Object?>> topics() => [
        for (final t
            in ((raw['hisn']! as Map<String, Object?>)['topics']! as List)
                .whereType<Map<String, Object?>>())
          {...t},
      ];
      AdhkarCatalog withTopics(List<Map<String, Object?>> list) =>
          AdhkarCatalog.fromJson({
            ...raw,
            'hisn': {...(raw['hisn']! as Map<String, Object?>), 'topics': list},
          });
      final original = topics();
      final target = original.firstWhere((t) => t['id'] == 'relief');
      final title = (target['title']! as Map)['en']! as String;

      Future<void> openIn(AdhkarCatalog catalog) =>
          _open(tester, _rel(HadithTargetType.hisn, 'relief'), adhkar: catalog);

      // As it is.
      await openIn(withTopics(original));
      expect(
        tester.widget<HisnScreen>(find.byType(HisnScreen)).initialTopicId,
        'relief',
      );
      expect(find.text(title), findsWidgets);

      // Reordered, a topic inserted in front, another deleted: still that topic.
      final changed = topics().reversed.toList()
        ..insert(0, {
          'id': 'brand-new',
          'title': {'ar': 'موضوع جديد', 'en': 'Brand new topic'},
          'chapterIds': [0],
        })
        ..removeWhere((t) => t['id'] == 'travel');
      await openIn(withTopics(changed));
      final screen = tester.widget<HisnScreen>(find.byType(HisnScreen));
      expect(screen.initialTopicId, 'relief');
      expect(find.text(title), findsWidgets);
      expect(screen.catalog.hisnTopics.first.id, 'brand-new');

      // The topic itself deleted: nothing opens, nothing else opens instead.
      await _open(
        tester,
        _rel(HadithTargetType.hisn, 'relief'),
        adhkar: withTopics(topics()..removeWhere((t) => t['id'] == 'relief')),
      );
      expect(find.byType(HisnScreen), findsNothing);
      expect(
        find.text('This item is not available on this device right now.'),
        findsOneWidget,
      );
    },
  );

  testWidgets('a comparative fiqh issue opens that issue', (tester) async {
    await _open(tester, _rel(HadithTargetType.fiqhIssue, 'issue-1'));
    expect(find.byType(FiqhIssueScreen), findsOneWidget);
    expect(find.text('A synthetic issue'), findsWidgets);
  });

  testWidgets('an item this device does not have opens nothing and says so', (
    tester,
  ) async {
    await _open(tester, _rel(HadithTargetType.article, 'no-such-article'));
    expect(find.byType(ArticleDetailScreen), findsNothing);
    expect(
      find.text('This item is not available on this device right now.'),
      findsOneWidget,
    );
  });

  test(
    'a library episode opens with its season and episode; a verse by number',
    () {
      const episode = HadithRelationship(
        id: 'rel-0123456789abcdef01234567',
        hadithId: 'mh:nav',
        targetType: HadithTargetType.seerahEpisode,
        targetId: 'seerah/ep-1',
        relationType: HadithRelationType.thematic,
        locator: {'season': 's1', 'episode': '7'},
      );
      final uri = Uri.parse(hadithTargetRoute(episode)!);
      expect(uri.path, AppRoutes.librarySection('seerah'));
      expect(uri.queryParameters, {'season': 's1', 'episode': '7'});
      expect(
        hadithTargetRoute(_rel(HadithTargetType.quranVerse, '2:255-257')),
        AppRoutes.verse(2, 255),
      );
      expect(hadithTargetRoute(_rel(HadithTargetType.article, 'a')), isNull);
    },
  );
}
