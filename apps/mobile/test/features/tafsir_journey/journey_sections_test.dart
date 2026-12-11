import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/features/tafsir_journey/data/journey_offline.dart';
import 'package:madar_al_huda/features/tafsir_journey/domain/journey_content.dart';
import 'package:madar_al_huda/features/tafsir_journey/presentation/journey_unit_panel.dart';
import 'package:material_ui/material_ui.dart';

const scope = (order: 1, verses: ['1:1', '1:2']);

/// Placeholder wording only; there is no religious text.
Map<String, Object?> unit({Object? sections}) => {
  'version': 1,
  'visibility': 'private_staging',
  'id': 'QTJ-001',
  'title': {'ar': 'وحدة تجريبية', 'en': 'Test unit'},
  'verses': scope.verses,
  'lessons': {
    'ar': {
      'text': 'درس تجريبي',
      'verses': {'1:1': 'شرح ١', '1:2': 'شرح ٢'},
    },
    'en': {
      'text': 'Lesson text fixture',
      'verses': {'1:1': 'Explanation one', '1:2': 'Explanation two'},
      'sections': ?sections,
    },
  },
  'activity': '',
  'questionCount': 0,
  'questions': <Object?>[],
  'related': <Object?>[],
};

JourneyUnitContent decode(Map<String, Object?> body) =>
    JourneyUnitContent.decode(
      jsonEncode(body),
      order: 1,
      verses: scope.verses,
      expected: JourneyVisibility.privateStaging,
    );

const sections = {
  'overview': 'Placeholder overview',
  'vocabulary': [
    {'term': 'Alpha', 'meaning': 'First placeholder', 'verse': '1:1'},
    {'term': 'Beta', 'meaning': 'Second placeholder', 'verse': '1:2'},
  ],
  'reflection': 'Placeholder reflection',
};

void main() {
  test('sections are optional and read per language', () {
    final plain = decode(unit());
    expect(plain.sectionsFor('en').isEmpty, isTrue);
    final full = decode(unit(sections: sections));
    expect(full.sectionsFor('en').overview, 'Placeholder overview');
    expect(full.sectionsFor('en').vocabulary.map((w) => w.term), [
      'Alpha',
      'Beta',
    ]);
    expect(full.sectionsFor('ar').isEmpty, isTrue);
  });

  test('malformed sections reject the unit, as the rest of it does', () {
    for (final bad in [
      'not a map',
      {'overview': ''},
      {
        'vocabulary': [
          {'term': 'Alpha', 'meaning': 'x', 'verse': '9:9'},
        ],
      },
      {
        'vocabulary': [
          {'term': '', 'meaning': 'x'},
        ],
      },
      {
        'vocabulary': List.filled(41, {'term': 'a', 'meaning': 'b'}),
      },
    ]) {
      expect(() => decode(unit(sections: bad)), throwsFormatException);
    }
  });

  Future<void> show(WidgetTester tester, JourneyUnitContent content) async {
    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          journeyContentProvider(scope).overrideWith(
            (_) async =>
                (content: content, json: '{}', saved: false, offline: false),
          ),
        ],
        child: const MaterialApp(
          locale: Locale('en'),
          localizationsDelegates: [
            AppLocalizations.delegate,
            ...GlobalMaterialLocalizations.delegates,
          ],
          supportedLocales: AppLocalizations.supportedLocales,
          home: Scaffold(
            body: SingleChildScrollView(
              child: JourneyUnitPanel(
                query: scope,
                ayah: '1:2',
                completed: false,
              ),
            ),
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();
  }

  testWidgets('the unit page shows each section the document has', (
    tester,
  ) async {
    await show(tester, decode(unit(sections: sections)));
    expect(find.text('Overview'), findsOneWidget);
    expect(find.text('Placeholder overview'), findsOneWidget);
    expect(find.text('Explanation two'), findsOneWidget);
    await tester.ensureVisible(find.text('Vocabulary'));
    await tester.tap(find.text('Vocabulary'));
    await tester.pumpAndSettle();
    // The opened card can reach below the fold; bring all of it into view.
    await tester.ensureVisible(
      find.byKey(const ValueKey('journey-vocabulary')),
    );
    await tester.pumpAndSettle();
    // This verse's word comes first.
    final beta = tester.getTopLeft(
      find.bySemanticsLabel('Beta: Second placeholder'),
    );
    final alpha = tester.getTopLeft(
      find.bySemanticsLabel('Alpha: First placeholder'),
    );
    expect(beta.dy, lessThan(alpha.dy));
    await tester.ensureVisible(find.text('Reflection'));
    await tester.tap(find.text('Reflection'));
    await tester.pumpAndSettle();
    expect(find.text('Placeholder reflection'), findsOneWidget);
  });

  testWidgets('a unit without sections looks as it did', (tester) async {
    await show(tester, decode(unit()));
    expect(find.text('Explanation two'), findsOneWidget);
    expect(find.text('Overview'), findsNothing);
    expect(find.text('Vocabulary'), findsNothing);
    expect(find.text('Reflection'), findsNothing);
  });
}
