import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:http/http.dart' as http;
import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../core/localization/generated/app_localizations.dart';
import '../core/theme/app_theme.dart';
import '../features/journeys/domain/lesson_markup.dart';
import '../features/journeys/presentation/journey_lesson_view.dart';
import 'pilot_review.dart';
import 'pilot_voice_composer.dart';

const pilotFileName = 'pilot-lessons.json';

/// One lesson, in both languages. When it came from the review channel it
/// also carries the hash of this exact text, the stage states and the reviews.
class PilotLesson {
  const PilotLesson(
    this.id,
    this.version,
    this.ar,
    this.en, {
    this.hash,
    this.state = const {},
    this.mine,
    this.needsMe = false,
    this.reviews = const [],
  });

  final String id;
  final int version;
  final LessonDocument ar;
  final LessonDocument en;
  final String? hash;
  final Map<String, String> state;
  final String? mine;
  final bool needsMe;
  final List<PilotReviewEntry> reviews;

  bool get reviewable => hash != null;

  LessonDocument document(String language) => language == 'ar' ? ar : en;
}

/// One lesson from a file or from the review channel; null when it does not
/// parse in both languages.
PilotLesson? pilotLessonFromJson(Object? item) {
  if (item case <Object?, Object?>{
    'id': final String id,
    'version': final int version,
    'ar': final String ar,
    'en': final String en,
  }) {
    final map = item;
    final arabic = LessonDocument.parse(ar);
    final english = LessonDocument.parse(en);
    if (arabic == null || english == null) return null;
    final state = map['state'];
    final reviews = map['reviews'];
    return PilotLesson(
      id,
      version,
      arabic,
      english,
      hash: map['hash'] is String ? map['hash'] as String : null,
      state: state is Map
          ? {
              for (final e in state.entries)
                if (e.key is String && e.value is String)
                  e.key as String: e.value as String,
            }
          : const {},
      mine: map['mine'] is String ? map['mine'] as String : null,
      needsMe: map['needsMe'] == true,
      reviews: reviews is List
          ? [for (final r in reviews) ?PilotReviewEntry.fromJson(r)]
          : const [],
    );
  }
  return null;
}

/// Reads `{"lessons":[{"id","version","ar","en"}]}`. A lesson that does not
/// parse in both languages is left out; a file that cannot be read gives none.
List<PilotLesson> parsePilotLessons(String raw) {
  try {
    final list = (jsonDecode(raw) as Map<String, Object?>)['lessons'] as List;
    return [for (final item in list) ?pilotLessonFromJson(item)];
  } on FormatException {
    return const [];
  } on TypeError {
    return const [];
  }
}

/// The lessons to add from pasted or filed JSON: `{"lessons":[…]}`, a list,
/// or one lesson. Null when it is none of these.
List<Object?>? pilotLessonsToAdd(String raw) {
  try {
    final json = jsonDecode(raw);
    final list = switch (json) {
      {'lessons': final List<Object?> lessons} => lessons,
      final List<Object?> lessons => lessons,
      {'id': _} => [json],
      _ => null,
    };
    return list == null || list.isEmpty ? null : list;
  } on FormatException {
    return null;
  }
}

class PilotApp extends StatefulWidget {
  const PilotApp({
    required this.file,
    required this.preferences,
    this.client,
    this.refreshEvery = const Duration(seconds: 30),
    this.audioDirectory,
    super.key,
  });

  /// The private lesson file, used when no reviewer key is set.
  final File file;
  final SharedPreferencesWithCache preferences;

  /// The HTTP client of the review channel (a test passes its own).
  final http.Client? client;

  /// How often the open app asks the server for changes.
  final Duration refreshEvery;

  /// Private application directory for unsent/offline voice recordings.
  final Directory? audioDirectory;

  @override
  State<PilotApp> createState() => _PilotAppState();
}

class _PilotAppState extends State<PilotApp> with WidgetsBindingObserver {
  late var _language = widget.preferences.getString('pilot.language') ?? 'ar';
  late var _dark = widget.preferences.getBool('pilot.dark') ?? false;
  late var _scale = widget.preferences.getDouble('pilot.scale') ?? 1.0;
  late final http.Client _client = widget.client ?? http.Client();
  late final File _cache = File('${widget.file.parent.path}/pilot-cache.json');
  late final Directory _audioDirectory =
      widget.audioDirectory ??
      Directory('${widget.file.parent.path}/pilot-audio');
  final _messenger = GlobalKey<ScaffoldMessengerState>();
  Timer? _timer;
  var _busy = false;
  PilotPerson? _person;
  String? _status;
  PilotAudioLimits _audioLimits = const PilotAudioLimits();
  List<PilotLesson> _lessons = const [];

  String? get _key => widget.preferences.getString('pilot.key');

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _lessons = _read();
    _timer = Timer.periodic(widget.refreshEvery, (_) => _refresh());
    unawaited(_refresh());
  }

  @override
  void dispose() {
    _timer?.cancel();
    WidgetsBinding.instance.removeObserver(this);
    if (widget.client == null) _client.close();
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) unawaited(_refresh());
  }

  /// With a key: the last answer of the server, so the list shows at once and
  /// works offline. Without one: the private file.
  List<PilotLesson> _read() {
    if (_key != null && _cache.existsSync()) {
      final feed = PilotFeed.parse(_cache.readAsStringSync());
      if (feed != null) {
        _person = feed.person;
        _audioLimits = feed.audioLimits;
        return [for (final item in feed.lessons) ?pilotLessonFromJson(item)];
      }
    }
    return widget.file.existsSync()
        ? parsePilotLessons(widget.file.readAsStringSync())
        : const [];
  }

  Future<void> _refresh({bool force = false}) async {
    final key = _key;
    if (key == null || _busy) return;
    _busy = true;
    try {
      final etag = force || !_cache.existsSync()
          ? null
          : widget.preferences.getString('pilot.etag');
      final (result, body, newTag) = await PilotApi(
        _client,
        key,
      ).fetch(etag: etag);
      if (!mounted) return;
      switch (result) {
        case PilotFetch.updated:
          final feed = PilotFeed.parse(body!);
          if (feed == null) {
            setState(() => _status = 'bad');
            return;
          }
          setState(() {
            _person = feed.person;
            _audioLimits = feed.audioLimits;
            _lessons = [
              for (final item in feed.lessons) ?pilotLessonFromJson(item),
            ];
            _status = null;
          });
          // The copy for offline use; the list is already showing.
          _cache.writeAsStringSync(body);
          if (newTag != null) {
            unawaited(widget.preferences.setString('pilot.etag', newTag));
          }
        case PilotFetch.unchanged:
          setState(() => _status = null);
        case PilotFetch.offline:
          setState(() => _status = 'offline');
        case PilotFetch.rejected:
          setState(() => _status = 'rejected');
      }
    } finally {
      _busy = false;
    }
  }

  void _set(VoidCallback change) {
    setState(change);
    widget.preferences
      ..setString('pilot.language', _language)
      ..setBool('pilot.dark', _dark)
      ..setDouble('pilot.scale', _scale);
  }

  Future<void> _askKey(BuildContext context) async {
    final ar = _language == 'ar';
    final controller = TextEditingController(text: _key ?? '');
    final result = await showDialog<String>(
      context: context,
      builder: (dialog) => AlertDialog(
        title: Text(ar ? 'مفتاح المراجعة' : 'Review key'),
        content: TextField(
          controller: controller,
          autocorrect: false,
          enableSuggestions: false,
          textDirection: TextDirection.ltr,
          decoration: InputDecoration(
            hintText: ar ? 'المفتاح الذي أعطاك إياه المالك' : 'mpk_…',
          ),
        ),
        actions: [
          if (_key != null)
            TextButton(
              onPressed: () => Navigator.of(dialog).pop(''),
              child: Text(ar ? 'إزالة المفتاح' : 'Remove key'),
            ),
          TextButton(
            onPressed: () => Navigator.of(dialog).pop(),
            child: Text(ar ? 'إلغاء' : 'Cancel'),
          ),
          FilledButton(
            onPressed: () => Navigator.of(dialog).pop(controller.text.trim()),
            child: Text(ar ? 'حفظ' : 'Save'),
          ),
        ],
      ),
    );
    if (result == null) return;
    if (result.isEmpty) {
      await widget.preferences.remove('pilot.key');
      await widget.preferences.remove('pilot.etag');
      if (_cache.existsSync()) _cache.deleteSync();
      setState(() {
        _person = null;
        _status = null;
        _lessons = _read();
      });
      return;
    }
    await widget.preferences.setString('pilot.key', result);
    await widget.preferences.remove('pilot.etag');
    setState(() => _status = null);
    await _refresh(force: true);
  }

  /// "Add lesson": a password the owner set on the server, then lesson JSON
  /// (pasted, or the file `pilot-add.json` in the app folder). The password
  /// is not in the app: the server checks it and locks a key after five
  /// wrong tries. The lessons then reach every reviewer.
  Future<void> _addLessons(BuildContext context) async {
    final key = _key;
    if (key == null) return;
    final ar = _language == 'ar';
    final password = TextEditingController();
    final json = TextEditingController();
    final file = File('${widget.file.parent.path}/pilot-add.json');
    final go = await showDialog<bool>(
      context: context,
      builder: (dialog) => AlertDialog(
        title: Text(ar ? 'إضافة درس' : 'Add lesson'),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              TextField(
                controller: password,
                obscureText: true,
                autocorrect: false,
                enableSuggestions: false,
                keyboardType: TextInputType.visiblePassword,
                decoration: InputDecoration(
                  labelText: ar ? 'كلمة السر' : 'Password',
                ),
              ),
              TextField(
                controller: json,
                maxLines: 8,
                autocorrect: false,
                textDirection: TextDirection.ltr,
                decoration: InputDecoration(
                  labelText: ar
                      ? 'JSON الدروس (الصقه هنا)'
                      : 'Lesson JSON (paste here)',
                  hintText: '{"lessons":[{"id":"lesson:journey:S-01","ar":"…","en":"…"}]}',
                ),
              ),
              TextButton(
                onPressed: () {
                  if (file.existsSync()) json.text = file.readAsStringSync();
                },
                child: Text(
                  ar ? 'قراءة من الملف pilot-add.json' : 'Read pilot-add.json',
                ),
              ),
            ],
          ),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(dialog).pop(false),
            child: Text(ar ? 'إلغاء' : 'Cancel'),
          ),
          FilledButton(
            onPressed: () => Navigator.of(dialog).pop(true),
            child: Text(ar ? 'إضافة' : 'Add'),
          ),
        ],
      ),
    );
    final secret = password.text;
    final raw = json.text;
    if (go != true || !context.mounted) return;
    final lessons = pilotLessonsToAdd(raw);
    String message;
    if (lessons == null) {
      message = ar
          ? 'الـ JSON غير صالح. المطلوب: {"lessons":[{"id","ar","en"}]}'
          : 'Invalid JSON. Expected {"lessons":[{"id","ar","en"}]}';
    } else {
      final (results, error) = await PilotApi(
        _client,
        key,
      ).addLessons(secret, lessons);
      if (results == null) {
        message = switch (error) {
          'wrong_password' => ar ? 'كلمة السر خاطئة.' : 'Wrong password.',
          'locked' =>
            ar
                ? 'محاولات كثيرة خاطئة. انتظر 15 دقيقة.'
                : 'Too many wrong tries. Wait 15 minutes.',
          'not_configured' =>
            ar
                ? 'لم تُضبط كلمة السر على الخادم بعد.'
                : 'No password is set on the server yet.',
          'offline' => ar ? 'لا اتصال بالخادم.' : 'No connection.',
          _ => ar ? 'رفض الخادم الطلب.' : 'The server refused the request.',
        };
      } else {
        message = [
          for (final r in results)
            '${r['id']}: ${switch (r['status']) {
              'created' => ar ? 'أُضيف (الإصدار ${r['version']})' : 'added (version ${r['version']})',
              'unchanged' => ar ? 'موجود بلا تغيير' : 'already there, unchanged',
              _ => '${ar ? 'رُفض' : 'refused'}: ${(r['problems'] as List?)?.join('; ') ?? ''}',
            }}',
        ].join('\n');
        await widget.preferences.remove('pilot.etag');
        unawaited(_refresh(force: true));
      }
    }
    if (!context.mounted) return;
    await showDialog<void>(
      context: context,
      builder: (dialog) => AlertDialog(
        content: SingleChildScrollView(child: SelectableText(message)),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(dialog).pop(),
            child: Text(ar ? 'حسنًا' : 'OK'),
          ),
        ],
      ),
    );
  }

  /// Sends one decision. Returns the lesson as it now stands, and an error
  /// text for the reviewer when it did not go through.
  Future<(PilotLesson?, String?)> _submit(
    PilotLesson lesson,
    String decision,
    String? notes,
  ) async {
    final ar = _language == 'ar';
    final key = _key;
    final hash = lesson.hash;
    if (key == null || hash == null) return (null, null);
    final (json, error) = await PilotApi(_client, key).review(
      lessonId: lesson.id,
      version: lesson.version,
      hash: hash,
      decision: decision,
      notes: notes,
    );
    if (json != null) {
      final updated = pilotLessonFromJson(json);
      if (updated != null && mounted) {
        await widget.preferences.remove('pilot.etag');
        setState(() {
          _lessons = [
            for (final l in _lessons) l.id == updated.id ? updated : l,
          ];
        });
        unawaited(_refresh(force: true));
        return (updated, null);
      }
    }
    if (error == 'lesson_changed') {
      unawaited(_refresh(force: true));
      return (
        null,
        ar ? 'تغيّر نص الدرس. حُدّثت القائمة؛ اقرأه من جديد ثم قرّر.' : 'The lesson changed. The list was refreshed; read it again, then decide.',
      );
    }
    return (
      null,
      error == 'offline'
          ? (ar ? 'لا اتصال. لم يُحفظ قرارك.' : 'No connection. Not saved.')
          : (ar ? 'تعذّر حفظ قرارك.' : 'Your decision was not saved.'),
    );
  }

  Future<(Map<String, Object?>?, String?)> _uploadAudio({
    required String lessonId,
    required int version,
    required String hash,
    required String path,
    required String idempotencyKey,
    required String notes,
    required void Function(int sent, int total) onProgress,
  }) async {
    final key = _key;
    if (key == null) return (null, 'unauthorized');
    final (json, error) = await PilotApi(_client, key).uploadAudio(
      path: path,
      lessonId: lessonId,
      version: version,
      hash: hash,
      idempotencyKey: idempotencyKey,
      notes: notes,
      onProgress: onProgress,
    );
    if (json != null && mounted) {
      final updated = pilotLessonFromJson(json);
      if (updated != null) {
        await widget.preferences.remove('pilot.etag');
        if (!mounted) return (json, error);
        setState(() {
          _lessons = [
            for (final lesson in _lessons)
              lesson.id == updated.id ? updated : lesson,
          ];
        });
        unawaited(_refresh(force: true));
      }
    }
    return (json, error);
  }

  @override
  Widget build(BuildContext context) {
    final ar = _language == 'ar';
    final shown = _lessons;
    return MaterialApp(
      scaffoldMessengerKey: _messenger,
      debugShowCheckedModeBanner: false,
      title: 'Madar pilot lessons',
      locale: Locale(_language),
      supportedLocales: const [Locale('ar'), Locale('en')],
      localizationsDelegates: const [
        AppLocalizations.delegate,
        ...GlobalMaterialLocalizations.delegates,
      ],
      theme: AppTheme.light(),
      darkTheme: AppTheme.dark(),
      themeMode: _dark ? ThemeMode.dark : ThemeMode.light,
      builder: (context, child) => MediaQuery(
        data: MediaQuery.of(context)
            .copyWith(textScaler: TextScaler.linear(_scale)),
        child: child!,
      ),
      home: Builder(
        builder: (context) => Scaffold(
          // The controls sit on their own row: beside the title they cut
          // it short on a narrow phone.
          appBar: AppBar(
            title: Text(ar ? 'دروس تجريبية خاصة' : 'Private pilot lessons'),
            bottom: PreferredSize(
              preferredSize: const Size.fromHeight(56),
              child: Row(
                mainAxisAlignment: MainAxisAlignment.end,
                children: [
                  TextButton(
                    onPressed: () => _set(() => _language = ar ? 'en' : 'ar'),
                    child: Text(ar ? 'English' : 'العربية'),
                  ),
                  IconButton(
                    tooltip: ar ? 'الوضع الداكن' : 'Dark mode',
                    onPressed: () => _set(() => _dark = !_dark),
                    icon: Icon(_dark ? Icons.light_mode : Icons.dark_mode),
                  ),
                  IconButton(
                    tooltip: ar ? 'حجم الخط' : 'Text size',
                    onPressed: () =>
                        _set(() => _scale = _scale >= 2 ? 1 : _scale + 0.25),
                    icon: const Icon(Icons.format_size),
                  ),
                  if (_key != null)
                    IconButton(
                      tooltip: ar ? 'إضافة درس' : 'Add lesson',
                      onPressed: () => _addLessons(context),
                      icon: const Icon(Icons.library_add),
                    ),
                  IconButton(
                    tooltip: ar ? 'مفتاح المراجعة' : 'Review key',
                    onPressed: () => _askKey(context),
                    icon: Icon(_key == null ? Icons.key_off : Icons.key),
                  ),
                ],
              ),
            ),
          ),
          body: Column(
            children: [
              if (_person case final person?)
                ListTile(
                  dense: true,
                  title: Text('${person.name} · ${person.label}'),
                  subtitle: _status == null
                      ? null
                      : Text(switch (_status) {
                          'offline' =>
                            ar
                                ? 'غير متصل: هذه آخر نسخة محفوظة'
                                : 'Offline: showing the last saved copy',
                          'rejected' =>
                            ar
                                ? 'المفتاح غير صالح أو أُلغي'
                                : 'The key is not valid or was revoked',
                          _ =>
                            ar
                                ? 'ردّ غير مفهوم من الخادم'
                                : 'Unexpected answer from the server',
                        }),
                )
              else if (_key != null && _status != null)
                ListTile(
                  dense: true,
                  title: Text(
                    _status == 'rejected'
                        ? (ar
                              ? 'المفتاح غير صالح أو أُلغي'
                              : 'The key is not valid or was revoked')
                        : (ar ? 'لا اتصال بالخادم' : 'Cannot reach the server'),
                  ),
                ),
              Expanded(
                child: _lessons.isEmpty
                    ? Center(
                        child: Padding(
                          padding: const EdgeInsets.all(24),
                          child: Column(
                            mainAxisSize: MainAxisSize.min,
                            children: [
                              Text(
                                _key != null
                                    ? (ar
                                          ? 'لا دروس بعد. اسحب للتحديث أو اضغط تحديث.'
                                          : 'No lessons yet. Press reload.')
                                    : (ar
                                          ? 'اضغط أيقونة المفتاح وأدخل مفتاح المراجعة، أو انسخ الملف إلى هذا المسار ثم اضغط تحديث:'
                                          : 'Tap the key icon and enter your review key, or copy the file to this path, then reload:'),
                                textAlign: TextAlign.center,
                              ),
                              if (_key == null)
                                SelectableText(
                                  widget.file.path,
                                  textDirection: TextDirection.ltr,
                                ),
                              const SizedBox(height: 16),
                              FilledButton(
                                onPressed: () {
                                  setState(() => _lessons = _read());
                                  unawaited(_refresh(force: true));
                                },
                                child: Text(ar ? 'تحديث' : 'Reload'),
                              ),
                            ],
                          ),
                        ),
                      )
                    : RefreshIndicator(
                        onRefresh: () => _refresh(force: true),
                        child: ListView(
                          physics: const AlwaysScrollableScrollPhysics(),
                          children: [
                            for (final lesson in shown)
                              _lessonTile(context, lesson, ar),
                          ],
                        ),
                      ),
              ),
            ],
          ),
        ),
      ),
    );
  }

  Widget _lessonTile(BuildContext context, PilotLesson lesson, bool ar) {
    final document = lesson.document(_language);
    final Widget? trailing = lesson.needsMe
        ? const Icon(Icons.rate_review)
        : switch (lesson.mine) {
            'approved' => const Icon(Icons.check_circle),
            'changes_requested' => const Icon(Icons.edit_note),
            _ =>
              (widget.preferences.getBool('pilot.done.${lesson.id}') ?? false)
                  ? const Icon(Icons.check_circle)
                  : null,
          };
    return ListTile(
      key: ValueKey(lesson.id),
      title: Text(document.title),
      subtitle: (document.subtitle ?? '').isEmpty
          ? null
          : Text(document.subtitle!),
      trailing: trailing,
      onTap: () async {
        await Navigator.of(context).push(
          MaterialPageRoute<void>(
            builder: (_) => PilotLessonPage(
              lesson: lesson,
              language: _language,
              preferences: widget.preferences,
              person: _person,
              ownerKey: _key,
              audioDirectory: _audioDirectory,
              audioLimits: _audioLimits,
              onReview: (decision, notes) => _submit(lesson, decision, notes),
              onUploadAudio: _uploadAudio,
            ),
          ),
        );
        setState(() {});
      },
    );
  }
}

/// One lesson; the reading position and "done" stay on the device. A
/// reviewer also sees what has been decided and can decide here.
class PilotLessonPage extends StatefulWidget {
  const PilotLessonPage({
    required this.lesson,
    required this.language,
    required this.preferences,
    this.person,
    this.ownerKey,
    this.audioDirectory,
    this.audioLimits = const PilotAudioLimits(),
    this.onReview,
    this.onUploadAudio,
    super.key,
  });

  final PilotLesson lesson;
  final String language;
  final SharedPreferencesWithCache preferences;
  final PilotPerson? person;
  final String? ownerKey;
  final Directory? audioDirectory;
  final PilotAudioLimits audioLimits;

  /// Sends a decision; returns the lesson as it now stands and an error text.
  final Future<(PilotLesson?, String?)> Function(
    String decision,
    String? notes,
  )?
  onReview;

  /// Uploads a private voice note (optionally with written text).
  final PilotVoiceUpload? onUploadAudio;

  @override
  State<PilotLessonPage> createState() => _PilotLessonPageState();
}

class _PilotLessonPageState extends State<PilotLessonPage> {
  String get _position => 'pilot.position.${widget.lesson.id}';
  late final _scroll = ScrollController(
    initialScrollOffset: widget.preferences.getDouble(_position) ?? 0,
  );
  late var _lesson = widget.lesson;
  var _sending = false;

  @override
  void dispose() {
    _scroll.dispose();
    super.dispose();
  }

  Future<void> _decide(String decision) async {
    final ar = widget.language == 'ar';
    String? notes;
    if (decision != 'approved') {
      notes = await _askNote(decision == 'note');
      if (notes == null) return;
    }
    setState(() => _sending = true);
    final (updated, error) = await widget.onReview!(decision, notes);
    if (!mounted) return;
    setState(() {
      _sending = false;
      if (updated != null) _lesson = updated;
    });
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(
        content: Text(
          error ?? (ar ? 'حُفظ قرارك باسمك.' : 'Saved under your name.'),
        ),
      ),
    );
  }

  Future<String?> _askNote(bool optionalNote) async {
    final ar = widget.language == 'ar';
    final controller = TextEditingController();
    final result = await showDialog<String>(
      context: context,
      builder: (dialog) => AlertDialog(
        title: Text(
          optionalNote
              ? (ar ? 'ملاحظة' : 'Note')
              : (ar ? 'ما الذي يحتاج تعديلًا؟' : 'What needs to change?'),
        ),
        content: TextField(
          controller: controller,
          maxLines: 6,
          maxLength: 2000,
          decoration: InputDecoration(
            hintText: ar
                ? 'اذكر الموضع والتصحيح المقترح'
                : 'Say where, and the correction you suggest',
          ),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(dialog).pop(),
            child: Text(ar ? 'إلغاء' : 'Cancel'),
          ),
          FilledButton(
            onPressed: () {
              final text = controller.text.trim();
              if (text.isNotEmpty) Navigator.of(dialog).pop(text);
            },
            child: Text(ar ? 'إرسال' : 'Send'),
          ),
        ],
      ),
    );
    return result;
  }

  Widget _reviewPanel(BuildContext context, bool ar) {
    final person = widget.person;
    final lesson = _lesson;
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              ar ? 'الملاحظات' : 'Notes',
              style: Theme.of(context).textTheme.titleMedium,
            ),
            const SizedBox(height: 8),
            for (final review in lesson.reviews.reversed) ...[
              const Divider(),
              Text(
                '${review.reviewer} · '
                '${(pilotDecisionNames[review.decision] ?? pilotDecisionNames['note']!).let((n) => ar ? n.$1 : n.$2)}',
                style: const TextStyle(fontWeight: FontWeight.bold),
              ),
              if (review.notes case final note? when note.isNotEmpty)
                Text(note),
              if (review.audio case final audio?) ...[
                const SizedBox(height: 6),
                PilotServerAudioPlayer(
                  audio: audio,
                  ownerKey: widget.ownerKey ?? '',
                ),
              ],
            ],
            if (person != null && widget.onReview != null) ...[
              const SizedBox(height: 12),
              if (lesson.mine != null && person.canJudge)
                Text(
                  ar
                      ? 'سبق أن قرّرت في هذا النص. يمكنك تغيير قرارك.'
                      : 'You already decided on this text. You may change it.',
                ),
              Wrap(
                spacing: 8,
                children: [
                  if (person.canJudge) ...[
                    FilledButton(
                      onPressed: _sending ? null : () => _decide('approved'),
                      child: Text(ar ? 'سليم' : 'Sound'),
                    ),
                    OutlinedButton(
                      onPressed: _sending
                          ? null
                          : () => _decide('changes_requested'),
                      child: Text(ar ? 'يحتاج تعديلًا' : 'Needs changes'),
                    ),
                  ],
                  OutlinedButton(
                    onPressed: _sending ? null : () => _decide('note'),
                    child: Text(ar ? 'إضافة ملاحظة' : 'Add a note'),
                  ),
                ],
              ),
            ],
            if (person != null &&
                widget.onUploadAudio != null &&
                lesson.hash != null &&
                widget.ownerKey != null &&
                widget.audioDirectory != null) ...[
              const SizedBox(height: 8),
              PilotVoiceComposer(
                lessonId: lesson.id,
                lessonVersion: lesson.version,
                lessonHash: lesson.hash!,
                ownerKey: widget.ownerKey!,
                limits: widget.audioLimits,
                audioDirectory: widget.audioDirectory!,
                preferences: widget.preferences,
                onUpload: widget.onUploadAudio!,
                onUploaded: (json) {
                  final updated = pilotLessonFromJson(json);
                  if (updated != null && mounted) {
                    setState(() => _lesson = updated);
                  }
                },
              ),
            ],
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final ar = widget.language == 'ar';
    return Scaffold(
      appBar: AppBar(),
      body: NotificationListener<ScrollEndNotification>(
        onNotification: (notification) {
          widget.preferences.setDouble(_position, notification.metrics.pixels);
          return false;
        },
        child: SingleChildScrollView(
          controller: _scroll,
          padding: const EdgeInsets.all(20),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              JourneyLessonView(
                lesson: _lesson.document(widget.language),
                language: widget.language,
              ),
              const SizedBox(height: 24),
              FilledButton(
                onPressed: () async {
                  await widget.preferences.setBool(
                    'pilot.done.${widget.lesson.id}',
                    true,
                  );
                  if (context.mounted) Navigator.of(context).pop();
                },
                child: Text(ar ? 'أتممت الدرس' : 'Mark as done'),
              ),
              if (_lesson.reviewable) ...[
                const SizedBox(height: 16),
                _reviewPanel(context, ar),
              ],
            ],
          ),
        ),
      ),
    );
  }
}

extension on (String, String) {
  String let(String Function((String, String)) pick) => pick(this);
}
