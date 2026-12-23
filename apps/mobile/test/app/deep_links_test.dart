import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/app/deep_links.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/features/quran/presentation/mushaf_fixed_page.dart';

import '../helpers/pump_app.dart';

void main() {
  test('app links map to in-app routes; others are ignored', () {
    expect(
      routeForLink(
        Uri.parse(
          'https://quran.abdulrahmanalsaeed.com/app/quran?surah=2&ayah=255',
        ),
      ),
      '/quran?surah=2&ayah=255',
    );
    expect(
      routeForLink(Uri.parse('https://quran.abdulrahmanalsaeed.com/app/')),
      AppRoutes.home,
    );
    expect(
      routeForLink(
        Uri.parse('https://quran.abdulrahmanalsaeed.com/app/library/names'),
      ),
      AppRoutes.names,
    );
    // A hadith by its stable id: what an article, a lesson or a shared link
    // can point to. The app opens it, or says it is not installed.
    expect(
      routeForLink(
        Uri.parse(
          'https://quran.abdulrahmanalsaeed.com/app/library/hadith?open=hadeethenc%3A5913',
        ),
      ),
      '/library/hadith?open=hadeethenc%3A5913',
    );
    expect(
      appLinkFor('/library/hadith?open=mh%3Anawawi-1').toString(),
      'https://quran.abdulrahmanalsaeed.com/app/library/hadith?open=mh%3Anawawi-1',
    );
    // Other hosts, schemes, paths and screens stay out.
    expect(routeForLink(Uri.parse('https://example.com/app/quran')), isNull);
    expect(
      routeForLink(Uri.parse('http://quran.abdulrahmanalsaeed.com/app/quran')),
      isNull,
    );
    expect(
      routeForLink(Uri.parse('https://quran.abdulrahmanalsaeed.com/admin/')),
      isNull,
    );
    expect(
      routeForLink(
        Uri.parse('https://quran.abdulrahmanalsaeed.com/app/settings'),
      ),
      isNull,
    );
    expect(
      routeForLink(Uri.parse('madar-al-huda://auth/callback?code=x')),
      isNull,
    );
  });

  test('shared links round-trip', () {
    final link = appLinkFor(AppRoutes.verse(2, 255));
    expect(
      link.toString(),
      'https://quran.abdulrahmanalsaeed.com/app/quran?surah=2&ayah=255',
    );
    expect(routeForLink(link), AppRoutes.verse(2, 255));
  });

  final link = Uri.parse(
    'https://quran.abdulrahmanalsaeed.com/app/quran?surah=2&ayah=255',
  );

  testWidgets('the link that starts the app opens its verse, even when the '
      'account took it from the stream', (tester) async {
    await pumpMadarApp(tester, initialAppLink: Future.value(link));
    await tester.pumpAndSettle();
    expect(find.byType(MushafFixedPage), findsWidgets);
  });

  testWidgets('a later link is not undone by the first one', (tester) async {
    final first = Completer<Uri?>();
    await pumpMadarApp(
      tester,
      appLinks: Stream.value(link),
      initialAppLink: first.future,
    );
    await tester.pumpAndSettle();
    first.complete(Uri.parse('https://quran.abdulrahmanalsaeed.com/app/'));
    await tester.pumpAndSettle();
    expect(find.byType(MushafFixedPage), findsWidgets);
  });

  testWidgets('the same link opens its verse again after reading elsewhere', (
    tester,
  ) async {
    final links = StreamController<Uri>();
    addTearDown(links.close);
    await pumpMadarApp(tester, appLinks: links.stream);
    final page = find.byWidgetPredicate(
      (widget) => widget is MushafFixedPage && widget.index == 41,
    );
    links.add(link);
    await tester.pumpAndSettle();
    expect(page.hitTestable(), findsOneWidget);
    await tester.fling(page, const Offset(300, 0), 1500);
    await tester.pumpAndSettle();
    expect(page.hitTestable(), findsNothing);
    links.add(link);
    await tester.pumpAndSettle();
    expect(page.hitTestable(), findsOneWidget);
  });
}
