import 'package:flutter_test/flutter_test.dart';
import 'package:intl/date_symbol_data_local.dart';
import 'package:madar_al_huda/app/deep_links.dart';
import 'package:madar_al_huda/core/content/app_settings.dart';
import 'package:madar_al_huda/core/content/widget_content.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/features/prayer/application/prayer_widget_sync.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';

const _feed = <String, Object?>{
  'app': {
    'promo': {'enabled': false},
    'widget_content': {
      'home': {
        'mode': 'fixed',
        'items': [
          {
            'title_en': 'Home fixture',
            'text_en': 'Published Home content',
            'source_en': 'Fixture source',
            'url': 'https://example.test/resource',
          },
        ],
      },
      'android': {
        'mode': 'daily',
        'items': [
          {'title_ar': 'العنصر الأول', 'text_ar': 'نص المثال الأول'},
          {
            'title_en': 'Second item',
            'text_en': 'Second fixture',
            'url': 'javascript:alert(1)',
          },
        ],
      },
    },
  },
};

void main() {
  setUpAll(() => initializeDateFormatting('en'));

  test(
    'published panels are independent and rotate on the local calendar date',
    () {
      final day = DateTime(1970, 1, 1, 22);
      final settings = AppSettings.fromFeed(_feed, day);
      expect(
        settings.homeWidgetContent.itemFor(day, 'ar')?.text,
        'Published Home content',
      );
      expect(
        settings.androidWidgetContent.itemFor(day, 'en')?.title,
        'العنصر الأول',
      );
      final tomorrow = settings.androidWidgetContent.itemFor(
        DateTime(1970, 1, 2),
        'en',
      );
      expect(tomorrow?.text, 'Second fixture');
      expect(tomorrow?.url, isNull);
      final old = AppSettings.fromFeed(null, day);
      expect(old.homeWidgetContent.itemFor(day, 'ar'), isNull);
      expect(old.androidWidgetContent.isEmpty, isTrue);
    },
  );

  test('Android receives the same published list without requiring a city', () {
    final settings = AppSettings.fromFeed(_feed, DateTime(2026));
    final data = homeWidgetData(
      days: const [],
      scheduleOn: (_) => throw StateError('No city was configured'),
      l10n: lookupAppLocalizations(AppLocales.english),
      language: 'en',
      place: '',
      style: WidgetStyle.violet,
      androidContent: settings.androidWidgetContent,
    );
    expect(data['featured'], {
      'daily': true,
      'interval_hours': 24,
      'items': [
        {'title': 'العنصر الأول', 'text': 'نص المثال الأول', 'source': ''},
        {'title': 'Second item', 'text': 'Second fixture', 'source': ''},
      ],
    });
    expect(
      routeForLink(appLinkFor(AppRoutes.widgetContent)),
      AppRoutes.widgetContent,
    );
  });

  test(
    'hourly intervals repeat across midnight and keep daily compatibility',
    () {
      WidgetContentPanel panel(Object hours) => WidgetContentPanel.fromJson({
        'mode': 'daily',
        'interval_hours': hours,
        'items': [
          {'text_en': 'First'},
          {'text_en': 'Second'},
        ],
      });

      for (final hours in [1, 2, 5, 23]) {
        final content = panel(hours);
        expect(
          content.itemFor(DateTime.utc(1970, 1, 1, hours - 1, 59), 'en')?.text,
          'First',
        );
        expect(
          content.itemFor(DateTime.utc(1970, 1, 1, hours), 'en')?.text,
          'Second',
        );
        expect(content.snapshot('en')['interval_hours'], hours);
      }

      final fiveHours = panel(5);
      expect(fiveHours.itemFor(DateTime.utc(1970, 1, 2), 'en')?.text, 'First');
      expect(
        fiveHours.itemFor(DateTime.utc(1970, 1, 2, 1), 'en')?.text,
        'Second',
      );
      expect(panel(24).itemFor(DateTime(1970, 1, 2), 'en')?.text, 'Second');
      expect(panel(25).intervalHours, 24);
    },
  );

  testWidgets('Home opens its custom item with the source and link', (
    tester,
  ) async {
    await pumpMadarApp(
      tester,
      initialLocation: AppRoutes.home,
      managedLibrary: _feed,
    );
    final card = find.byKey(const Key('home-featured-content'));
    await tester.scrollUntilVisible(
      card,
      200,
      scrollable: find.byType(Scrollable).first,
    );
    await tester.ensureVisible(card);
    await tester.pumpAndSettle();
    expect(find.text('Home fixture'), findsOneWidget);
    expect(find.byKey(const Key('home-hadith-day-slot')), findsNothing);
    await tester.tap(find.text('Home fixture'));
    await tester.pumpAndSettle();
    expect(find.text('Published Home content'), findsOneWidget);
    expect(find.text('Fixture source'), findsOneWidget);
    expect(find.text('Open link'), findsOneWidget);
  });

  testWidgets('the native widget route opens its own active text', (
    tester,
  ) async {
    await pumpMadarApp(
      tester,
      initialLocation: AppRoutes.widgetContent,
      managedLibrary: _feed,
    );
    final selected = AppSettings.fromFeed(
      _feed,
      DateTime.now(),
    ).androidWidgetContent.itemFor(DateTime.now(), 'en')!;
    expect(find.text(selected.text), findsOneWidget);
    expect(find.text('Published Home content'), findsNothing);
  });
}
