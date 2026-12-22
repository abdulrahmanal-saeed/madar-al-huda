import 'dart:async';
import 'dart:io';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/content/collection_downloads.dart';
import 'package:madar_al_huda/core/content/download_notice.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/features/downloads/presentation/download_notice_sync.dart';
import 'package:madar_al_huda/features/learning/data/learning_catalog.dart';
import 'package:madar_al_huda/features/learning/data/learning_files.dart';
import 'package:madar_al_huda/features/quran/data/chapter_reciters.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_source.dart';
import 'package:madar_al_huda/features/quran/data/offline_recitations.dart';
import 'package:material_ui/material_ui.dart';

const _second = Duration(seconds: 1);

void main() {
  late _Notices notices;
  late ProviderContainer container;

  Future<void> open(WidgetTester tester, {String language = 'ar'}) async {
    notices = _Notices();
    container = ProviderContainer(
      overrides: [
        downloadNoticesProvider.overrideWithValue(notices),
        mushafDownloadProvider.overrideWith(_Mushafs.new),
        offlineAudioStoreProvider.overrideWithValue(_Store()),
      ],
    );
    addTearDown(container.dispose);
    await tester.pumpWidget(
      UncontrolledProviderScope(
        container: container,
        child: Localizations(
          locale: Locale(language),
          delegates: const [DefaultWidgetsLocalizations.delegate],
          child: const DownloadNoticeSync(child: SizedBox()),
        ),
      ),
    );
  }

  _Mushafs mushafs() =>
      container.read(mushafDownloadProvider.notifier) as _Mushafs;

  testWidgets('shows a batch, then its progress, then nothing', (tester) async {
    await open(tester);
    final files = [for (var i = 0; i < 3; i++) Completer<void>()];
    final batch = container.read(collectionDownloadsProvider.notifier);
    unawaited(
      batch.start('ماهر المعيقلي', [
        for (final file in files) () => file.future,
      ]),
    );
    await tester.pump();
    expect(notices.shown, isEmpty, reason: 'a short download shows nothing');
    await tester.pump(_second);
    expect(notices.shown.single, (
      title: 'جارٍ تنزيل ماهر المعيقلي',
      text: '٠ من ٣',
      done: 0,
      total: 3,
      stop: 'إلغاء التنزيل',
    ));
    expect(notices.route, AppRoutes.downloads);

    files[0].complete();
    await tester.pump();
    expect(notices.shown, hasLength(1), reason: 'at most one update a second');
    await tester.pump(_second);
    expect(notices.shown.last.text, '١ من ٣');

    files[1].complete();
    files[2].complete();
    await tester.pump();
    expect(notices.hidden, 1);
    await tester.pump(const Duration(minutes: 2));
    expect(notices.shown, hasLength(2));
  });

  testWidgets('a download over in under a second shows nothing', (
    tester,
  ) async {
    await open(tester);
    await container.read(collectionDownloadsProvider.notifier).start('x', [
      () async {},
    ]);
    await tester.pump(const Duration(minutes: 1));
    expect(notices.shown, isEmpty);
    expect(notices.hidden, 0);
  });

  testWidgets('the button stops a batch and says so until it ends', (
    tester,
  ) async {
    await open(tester);
    final first = Completer<void>();
    var second = false;
    final batch = container.read(collectionDownloadsProvider.notifier);
    unawaited(
      batch.start('ماهر المعيقلي', [
        () => first.future,
        () async => second = true,
      ]),
    );
    await tester.pump(_second);
    notices.press();
    expect(batch.stopping, isTrue);
    expect(notices.shown.last.title, 'جارٍ إيقاف التنزيل…');
    expect(notices.shown.last.stop, isNull);

    first.completeError(const DownloadStopped());
    await tester.pump();
    await tester.pump();
    expect(second, isFalse);
    expect(notices.hidden, 1);
    expect(
      container.read(collectionDownloadsProvider)?.interrupted,
      isTrue,
      reason: 'the app offers to continue',
    );
  });

  testWidgets('a Mushaf the user asked for shows; the background one does '
      'not', (tester) async {
    await open(tester, language: 'en');
    mushafs().put(MushafSource.tajweed, saved: 40, byUser: false);
    await tester.pump(const Duration(seconds: 3));
    expect(notices.shown, isEmpty);

    mushafs().put(MushafSource.tajweed, saved: 120);
    await tester.pump(_second);
    expect(notices.shown.single, (
      title: 'Downloading Tajweed Mushaf',
      text: '120 of 604',
      done: 120,
      total: 604,
      stop: 'Cancel download',
    ));
    notices.press();
    expect(mushafs().stopped, [MushafSource.tajweed]);
    mushafs().put(MushafSource.tajweed, saved: 121, running: false);
    await tester.pump();
    expect(notices.hidden, 1);
  });

  testWidgets('one surah shows its name and percentage and can be stopped', (
    tester,
  ) async {
    await open(tester);
    final downloads = container.read(audioDownloadProvider.notifier);
    final store = container.read(offlineAudioStoreProvider) as _Store;
    final reader = publishedChapterReciters.first;
    final run = downloads.download(reader, 2, title: 'البقرة، ماهر المعيقلي');
    final failed = expectLater(run, throwsA(isA<DownloadStopped>()));
    await tester.pump(_second);
    expect(notices.shown.last.title, 'جارٍ تنزيل البقرة، ماهر المعيقلي');
    expect(notices.shown.last.total, 0, reason: 'the size is not known yet');
    store.progress(.45);
    await tester.pump(_second);
    expect(notices.shown.last.text, '٤٥٪');
    notices.press();
    store.chunk();
    await failed;
    await tester.pump();
    expect(notices.hidden, 1);
    expect(container.read(audioDownloadProvider), isNull);
  });

  testWidgets('several downloads share one notification', (tester) async {
    await open(tester);
    final file = Completer<void>();
    unawaited(
      container.read(collectionDownloadsProvider.notifier).start('قصص', [
        () => file.future,
        () async {},
      ]),
    );
    mushafs().put(MushafSource.madinah, saved: 302);
    await tester.pump(_second);
    expect(notices.shown.single.title, 'جارٍ التنزيل: ٢');
    expect(notices.shown.single.text, 'مصحف المدينة، قصص');
    expect(notices.shown.single.done, 25);
    notices.press();
    expect(mushafs().stopped, [MushafSource.madinah]);
    expect(
      container.read(collectionDownloadsProvider.notifier).stopping,
      isTrue,
    );
    file.complete();
    mushafs().put(MushafSource.madinah, saved: 302, running: false);
    await tester.pump();
    await tester.pump();
    expect(notices.hidden, 1);
  });

  testWidgets('a slow download keeps its notification alive', (tester) async {
    await open(tester);
    final file = Completer<void>();
    unawaited(
      container.read(collectionDownloadsProvider.notifier).start('قصص', [
        () => file.future,
      ]),
    );
    await tester.pump(_second);
    await tester.pump(DownloadNoticeSync.heartbeat);
    expect(notices.shown, hasLength(2));
    file.complete();
    await tester.pump();
    await tester.pump(DownloadNoticeSync.heartbeat);
    expect(notices.shown, hasLength(2));
  });

  test('a stopped file ends mid-way and leaves nothing behind', () async {
    final dir = await Directory.systemTemp.createTemp('madar-stop-test');
    addTearDown(() => dir.delete(recursive: true));
    var stop = false;
    var sent = 0;
    Stream<List<int>> body(List<int> head) async* {
      yield head;
      for (sent = 1; sent < 100; sent++) {
        if (sent == 3) stop = true;
        yield List.filled(4, 1);
      }
    }

    final reader = publishedChapterReciters.first;
    final audio = OfflineAudioStore(
      () async => dir,
      MockClient.streaming(
        (_, _) async => http.StreamedResponse(
          body([255, 251, 144, 100]),
          200,
          headers: {'content-type': 'audio/mpeg'},
        ),
      ),
    );
    await expectLater(
      audio.download(reader, 2, (_) {}, stopped: () => stop),
      throwsA(isA<DownloadStopped>()),
    );
    expect(sent, lessThan(10));
    expect(await audio.saved(), isEmpty);

    stop = false;
    const media = LessonMedia('adam-001.mp4', 400, LessonFormat.video);
    final files = LearningFiles(
      () async => dir,
      MockClient.streaming(
        (_, _) async => http.StreamedResponse(
          body([1, 1, 1, 1]),
          200,
          headers: {'content-type': 'video/mp4'},
        ),
      ),
      base: Uri.https('media.example.test', '/'),
    );
    await expectLater(
      files.download(media, stopped: () => stop),
      throwsA(isA<DownloadStopped>()),
    );
    expect(sent, lessThan(10));
    expect(await files.saved(media), isNull);
    expect(
      await dir.list(recursive: true).where((entry) => entry is File).toList(),
      isEmpty,
    );
  });

  testWidgets('the Android channel carries both directions', (tester) async {
    const channel = AndroidDownloadNotices.channel;
    final messenger = tester.binding.defaultBinaryMessenger;
    final calls = <MethodCall>[];
    messenger.setMockMethodCallHandler(channel, (call) async {
      calls.add(call);
      return null;
    });
    addTearDown(() => messenger.setMockMethodCallHandler(channel, null));
    var pressed = 0;
    const android = AndroidDownloadNotices();
    android.listen(() => pressed++);
    await android.show((
      title: 't',
      text: 'x',
      done: 1,
      total: 3,
      stop: 's',
    ), route: '/r');
    await android.hide();
    expect(calls.first.method, 'show');
    expect(calls.first.arguments, {
      'title': 't',
      'text': 'x',
      'done': 1,
      'total': 3,
      'stop': 's',
      'route': '/r',
    });
    expect(calls.last.method, 'hide');
    await messenger.handlePlatformMessage(
      channel.name,
      channel.codec.encodeMethodCall(const MethodCall('stop')),
      (_) {},
    );
    expect(pressed, 1);
    // A phone that refuses the notification never breaks the download.
    messenger.setMockMethodCallHandler(
      channel,
      (_) async => throw PlatformException(code: 'no'),
    );
    await android.hide();
  });
}

class _Notices extends DownloadNotices {
  final shown = <DownloadNotice>[];
  String? route;
  int hidden = 0;
  late void Function() press;

  @override
  void listen(void Function() onStop) => press = onStop;

  @override
  Future<void> show(DownloadNotice notice, {required String route}) async {
    shown.add(notice);
    this.route = route;
  }

  @override
  Future<void> hide() async => hidden++;
}

class _Mushafs extends MushafDownloader {
  final stopped = <MushafSource>[];
  final _quiet = <MushafSource>{};

  void put(
    MushafSource source, {
    required int saved,
    bool running = true,
    bool byUser = true,
  }) {
    byUser ? _quiet.remove(source) : _quiet.add(source);
    state = {
      ...state,
      source: (source: source, saved: saved, running: running, failed: false),
    };
  }

  @override
  bool automatic(MushafSource source) => _quiet.contains(source);

  @override
  void stop(MushafSource source) => stopped.add(source);
}

/// A download driven by the test: [progress] reports, [chunk] lets the store
/// notice a stop.
class _Store extends OfflineAudioStore {
  _Store() : super(() async => Directory.systemTemp, http.Client());

  late void Function(double?) progress;
  late void Function() chunk;

  @override
  Future<void> download(
    ChapterReciter reader,
    int chapter,
    void Function(double?) onProgress, {
    bool Function()? stopped,
  }) {
    final done = Completer<void>();
    progress = onProgress;
    chunk = () {
      if (stopped?.call() ?? false) {
        done.completeError(const DownloadStopped());
      }
    };
    return done.future;
  }
}
