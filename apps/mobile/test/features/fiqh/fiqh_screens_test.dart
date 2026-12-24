import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/routing/app_sections.dart';
import 'package:madar_al_huda/features/articles/presentation/articles_screen.dart';
import 'package:madar_al_huda/features/fiqh/data/fiqh_catalog.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';

Map<String, Object?> _pair(String ar, String en) => {'ar': ar, 'en': en};

FiqhCatalog _catalog({Map<String, Object?>? summary}) => FiqhCatalog.decode({
  'schemaVersion': 1,
  'kind': 'published_fiqh',
  'disclaimer': _pair('بيانات اختبار فقط', 'Synthetic data only'),
  'categories': [
    {'id': 'purity', 'title': _pair('الطهارة', 'Purity')},
    {'id': 'prayer', 'title': _pair('الصلاة', 'Prayer')},
  ],
  'issues': [
    for (final (id, category) in [('first', 'purity'), ('second', 'prayer')])
      {
        'id': id,
        'slug': id,
        'number': 'FIQH-$id',
        'categoryId': category,
        'revision': 1,
        'status': 'published',
        'title': _pair('مسألة $id', 'Issue $id'),
        'summary': summary ?? _pair('ملخص', 'Summary of $id'),
        'positions': {
          for (final school in fiqhSchools)
            school: {
              'ruling': _pair('قول $school', 'Ruling $school'),
              'reasoning': _pair('تعليل $school', 'Reasoning $school'),
            },
        },
      },
  ],
});

void main() {
  testWidgets(
    'fiqh list filters by chapter and the comparison switches aspect',
    (tester) async {
      await pumpMadarApp(
        tester,
        initialLocation: AppSection.fiqh.path,
        fiqhCatalog: _catalog(),
      );
      expect(find.byKey(const ValueKey('fiqh-issue-first')), findsOneWidget);
      expect(find.byKey(const ValueKey('fiqh-issue-second')), findsOneWidget);
      await tester.ensureVisible(find.text('Prayer (1)'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Prayer (1)'));
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('fiqh-issue-first')), findsNothing);
      expect(find.byKey(const ValueKey('fiqh-issue-second')), findsOneWidget);

      await tester.ensureVisible(
        find.byKey(const ValueKey('fiqh-issue-second')),
      );
      await tester.tap(find.byKey(const ValueKey('fiqh-issue-second')));
      await tester.pumpAndSettle();
      for (final school in fiqhSchools) {
        expect(find.byKey(ValueKey('fiqh-school-$school')), findsOneWidget);
      }
      await tester.tap(find.byKey(const Key('fiqh-compare')));
      await tester.pumpAndSettle();
      expect(find.text('Ruling hanafi'), findsOneWidget);
      await tester.tap(find.text('Reasoning').first);
      await tester.pumpAndSettle();
      expect(find.text('Reasoning hanbali'), findsOneWidget);
      expect(find.text('Ruling hanbali'), findsNothing);
    },
  );

  testWidgets('a ruling with its own semicolon still shows as the four '
      'schools', (tester) async {
    await pumpMadarApp(
      tester,
      initialLocation: AppSection.fiqh.path,
      fiqhCatalog: _catalog(
        summary: _pair(
          'الحنفي: لا ينقض؛ وللمباشرة تفصيل.؛ المالكي: ينقض.؛ '
              'الشافعي: ينقض.؛ الحنبلي: ينقض.',
          // Some published English summaries name the schools by their ids.
          'hanafi: No; with details.; maliki: Yes.; shafii: Yes.; '
              'hanbali: Yes.',
        ),
      ),
    );
    expect(find.text('No; with details.'), findsNWidgets(2));
    expect(find.text('Shafi‘i'), findsNWidgets(2));
  });

  test('article cards show a reading time and an excerpt', () {
    final article = {
      'body': _pair('', '# Heading\n\n**First** line.\n${'word ' * 450}'),
      'description': _pair('', ''),
    };
    expect(articleMinutes(article, false), 3);
    expect(articleExcerpt(article, false), startsWith('Heading First line.'));
    expect(
      articleExcerpt({...article, 'description': _pair('', 'Given')}, false),
      'Given',
    );
  });
}
