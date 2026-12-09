p = 'apps/mobile/lib/core/content/academy_v3.dart'
s = open(p, encoding='utf-8').read()

s = s.replace(
    "    final Map? data = manifest != null\n        ? manifest['data'] as Map?\n        : (savedManifest is Map ? savedManifest : null);",
    "    final Map<Object?, Object?>? data = manifest != null\n        ? manifest['data'] as Map<Object?, Object?>?\n        : (savedManifest is Map<Object?, Object?> ? savedManifest : null);",
)
s = s.replace("(data['planned'] as Map? ?? const {}).map(", "(data['planned'] as Map<Object?, Object?>? ?? const {}).map(")
s = s.replace("levelList.whereType<Map>()", "levelList.whereType<Map<Object?, Object?>>()")
s = s.replace("(level['tracks'] as List? ?? const []).whereType<Map>()", "(level['tracks'] as List<Object?>? ?? const []).whereType<Map<Object?, Object?>>()")
s = s.replace("(body['items'] as List? ?? const []).whereType<Map>()", "(body['items'] as List<Object?>? ?? const []).whereType<Map<Object?, Object?>>()")
s = s.replace("(data['exams'] as List? ?? const []).whereType<Map>()", "(data['exams'] as List<Object?>? ?? const []).whereType<Map<Object?, Object?>>()")
s = s.replace("""            if (item['revision'] is int)
              revisions[id] = item['revision'] as int;""",
"""            final revision = item['revision'];
            if (revision is int) {
              revisions[id] = revision;
            }""")
s = s.replace("""    final lessonsOut = <String, Map<String, Object?>>{};""",
              """    final lessonsOut = <String, Map<String, Map<String, Object?>>>{};""")
s = s.replace("""          lessonsOut
                  .putIfAbsent(level, () => {})
                  .putIfAbsent(track, () => {})[id] =
              body;""",
"""          lessonsOut
              .putIfAbsent(level, () => <String, Map<String, Object?>>{})
              .putIfAbsent(track, () => <String, Object?>{})[id] = body;""")
s = s.replace("""            final target = keysOut
                .putIfAbsent(level, () => {})
                .putIfAbsent(track, () => <String, Object?>{});""",
"""            final target = keysOut
                .putIfAbsent(level, () => <String, Map<String, Object?>>{})
                .putIfAbsent(track, () => <String, Object?>{});""")
s = s.replace("            if (cachedIds is List) {", "            if (cachedIds is List<Object?>) {")
s = s.replace("          final cached = (savedTracks is Map ? savedTracks[code] : null);",
              "          final cached = (savedTracks is Map<Object?, Object?> ? savedTracks[code] : null);")
s = s.replace("          final cachedIds = (cached is Map ? cached[trackCode] : null);",
              "          final cachedIds = (cached is Map<Object?, Object?> ? cached[trackCode] : null);")
open(p, 'w', encoding='utf-8', newline='\n').write(s)
print('academy_v3 types fixed')

p = 'apps/mobile/lib/features/academy/data/academy_data.dart'
s = open(p, encoding='utf-8').read()
s = s.replace("""import '../../../core/content/app_settings.dart';
import '../../../core/content/hosted_feed.dart';
import '../../../core/content/academy_v3.dart';""",
"""import '../../../core/content/academy_v3.dart';
import '../../../core/content/app_settings.dart';
import '../../../core/content/hosted_feed.dart';""")
open(p, 'w', encoding='utf-8', newline='\n').write(s)
print('import order fixed')

p = 'apps/mobile/test/core/content/academy_v3_test.dart'
s = open(p, encoding='utf-8').read()
s = s.replace("final catalog = first!['catalog']! as Map;", "final catalog = first!['catalog']! as Map<Object?, Object?>;")
s = s.replace("expect(((catalog['levels'] as Map)['FND'] as Map)['AQD'], [", "expect(((catalog['levels'] as Map<Object?, Object?>)['FND'] as Map<Object?, Object?>)['AQD'], [")
s = s.replace("expect(((catalog['levels'] as Map)['INT'] as Map)['PUR'], ['INT-PUR-01']);", "expect(((catalog['levels'] as Map<Object?, Object?>)['INT'] as Map<Object?, Object?>)['PUR'], ['INT-PUR-01']);")
s = s.replace("final lesson = (((first['lessons'] as Map)['FND'] as Map)['AQD'] as Map);", "final lesson = (((first['lessons'] as Map<Object?, Object?>)['FND'] as Map<Object?, Object?>)['AQD'] as Map<Object?, Object?>);")
s = s.replace("expect((lesson['FND-AQD-01'] as Map)['revision'], 1);", "expect((lesson['FND-AQD-01'] as Map<Object?, Object?>)['revision'], 1);")
s = s.replace("expect((first['quizKeys'] as Map)['FND'], isA<Map>());", "expect((first['quizKeys'] as Map<Object?, Object?>)['FND'], isA<Map<Object?, Object?>>());")
s = s.replace("expect((first['exams'] as Map)['FND-AQD-EXAM'], isA<Map>());", "expect((first['exams'] as Map<Object?, Object?>)['FND-AQD-EXAM'], isA<Map<Object?, Object?>>());")
s = s.replace("final updated = ((third!['lessons'] as Map)['FND'] as Map)['AQD'] as Map;", "final updated = ((third!['lessons'] as Map<Object?, Object?>)['FND'] as Map<Object?, Object?>)['AQD'] as Map<Object?, Object?>;")
s = s.replace("expect((updated['FND-AQD-02'] as Map)['revision'], 7);", "expect((updated['FND-AQD-02'] as Map<Object?, Object?>)['revision'], 7);")
s = s.replace("expect((updated['FND-AQD-01'] as Map)['revision'], 1);", "expect((updated['FND-AQD-01'] as Map<Object?, Object?>)['revision'], 1);")
s = s.replace("expect((saved!['lessons'] as Map)['FND'], isA<Map>());", "expect((saved!['lessons'] as Map<Object?, Object?>)['FND'], isA<Map<Object?, Object?>>());")
open(p, 'w', encoding='utf-8', newline='\n').write(s)
print('test types fixed')
