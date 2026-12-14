import 'dart:convert';
import 'dart:io';

import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../core/localization/generated/app_localizations.dart';
import '../core/theme/app_theme.dart';
import '../features/journeys/domain/lesson_markup.dart';
import '../features/journeys/presentation/journey_lesson_view.dart';

const pilotFileName = 'pilot-lessons.json';

/// One lesson of the private file, in both languages.
class PilotLesson {
  const PilotLesson(this.id, this.version, this.ar, this.en);

  final String id;
  final int version;
  final LessonDocument ar;
  final LessonDocument en;

  LessonDocument document(String language) => language == 'ar' ? ar : en;
}

/// Reads `{"lessons":[{"id","version","ar","en"}]}`. A lesson that does not
/// parse in both languages is left out; a file that cannot be read gives none.
List<PilotLesson> parsePilotLessons(String raw) {
  try {
    final list = (jsonDecode(raw) as Map<String, Object?>)['lessons'] as List;
    return [
      for (final item in list.whereType<Map<Object?, Object?>>())
        if (item case <Object?, Object?>{
          'id': final String id,
          'version': final int version,
          'ar': final String ar,
          'en': final String en,
        })
          if ((LessonDocument.parse(ar), LessonDocument.parse(en)) case (
            final LessonDocument arabic,
            final LessonDocument english,
          ))
            PilotLesson(id, version, arabic, english),
    ];
  } on FormatException {
    return const [];
  } on TypeError {
    return const [];
  }
}

class PilotApp extends StatefulWidget {
  const PilotApp({required this.file, required this.preferences, super.key});

  final File file;
  final SharedPreferencesWithCache preferences;

  @override
  State<PilotApp> createState() => _PilotAppState();
}

class _PilotAppState extends State<PilotApp> {
  late var _language = widget.preferences.getString('pilot.language') ?? 'ar';
  late var _dark = widget.preferences.getBool('pilot.dark') ?? false;
  late var _scale = widget.preferences.getDouble('pilot.scale') ?? 1.0;
  late var _lessons = _read();

  List<PilotLesson> _read() => widget.file.existsSync()
      ? parsePilotLessons(widget.file.readAsStringSync())
      : const [];

  void _set(VoidCallback change) {
    setState(change);
    widget.preferences
      ..setString('pilot.language', _language)
      ..setBool('pilot.dark', _dark)
      ..setDouble('pilot.scale', _scale);
  }

  @override
  Widget build(BuildContext context) {
    final ar = _language == 'ar';
    return MaterialApp(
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
                ],
              ),
            ),
          ),
          body: _lessons.isEmpty
              ? Center(
                  child: Padding(
                    padding: const EdgeInsets.all(24),
                    child: Column(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Text(
                          ar
                              ? 'انسخ الملف إلى هذا المسار ثم اضغط تحديث:'
                              : 'Copy the file to this path, then reload:',
                        ),
                        SelectableText(
                          widget.file.path,
                          textDirection: TextDirection.ltr,
                        ),
                        const SizedBox(height: 16),
                        FilledButton(
                          onPressed: () => setState(() => _lessons = _read()),
                          child: Text(ar ? 'تحديث' : 'Reload'),
                        ),
                      ],
                    ),
                  ),
                )
              : ListView(
                  children: [
                    for (final lesson in _lessons)
                      ListTile(
                        key: ValueKey(lesson.id),
                        title: Text(lesson.document(_language).title),
                        subtitle: switch (lesson.document(_language).subtitle) {
                          final String text => Text(text),
                          null => null,
                        },
                        trailing:
                            (widget.preferences.getBool(
                                  'pilot.done.${lesson.id}',
                                ) ??
                                false)
                            ? const Icon(Icons.check_circle)
                            : null,
                        onTap: () async {
                          await Navigator.of(context).push(
                            MaterialPageRoute<void>(
                              builder: (_) => PilotLessonPage(
                                lesson: lesson,
                                language: _language,
                                preferences: widget.preferences,
                              ),
                            ),
                          );
                          setState(() {});
                        },
                      ),
                  ],
                ),
        ),
      ),
    );
  }
}

/// One lesson; the reading position and "done" stay on the device.
class PilotLessonPage extends StatefulWidget {
  const PilotLessonPage({
    required this.lesson,
    required this.language,
    required this.preferences,
    super.key,
  });

  final PilotLesson lesson;
  final String language;
  final SharedPreferencesWithCache preferences;

  @override
  State<PilotLessonPage> createState() => _PilotLessonPageState();
}

class _PilotLessonPageState extends State<PilotLessonPage> {
  String get _position => 'pilot.position.${widget.lesson.id}';
  late final _scroll = ScrollController(
    initialScrollOffset: widget.preferences.getDouble(_position) ?? 0,
  );

  @override
  void dispose() {
    _scroll.dispose();
    super.dispose();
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
                lesson: widget.lesson.document(widget.language),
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
            ],
          ),
        ),
      ),
    );
  }
}
