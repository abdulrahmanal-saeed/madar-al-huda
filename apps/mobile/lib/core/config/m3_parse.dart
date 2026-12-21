/// Small parsers shared by the M3 configuration boundary. Every malformed
/// field throws a [FormatException] so callers reject the whole candidate.
library;

Map<String, Object?> m3Object(Object? value, String label) {
  if (value is! Map) throw FormatException('$label must be an object');
  final out = <String, Object?>{};
  for (final entry in value.entries) {
    final key = entry.key;
    if (key is! String) throw FormatException('$label has a non-string key');
    out[key] = entry.value;
  }
  return out;
}

List<Object?> m3Array(Object? value, String label) {
  if (value is! List) throw FormatException('$label must be a list');
  return List<Object?>.unmodifiable(value);
}

String m3String(Object? value, String label, {int maxBytes = 4096}) {
  if (value is! String) throw FormatException('$label must be a string');
  if (value.length > maxBytes) throw FormatException('$label is too long');
  return value;
}

int m3IntRange(Object? value, int min, int max, String label) {
  if (value is! int || value < min || value > max) {
    throw FormatException('$label is out of range');
  }
  return value;
}

bool m3Bool(Object? value, String label) {
  if (value is! bool) throw FormatException('$label must be boolean');
  return value;
}

void m3ExactKeys(Map<String, Object?> value, Set<String> keys, String label) {
  final actual = value.keys.toSet();
  if (actual.length != keys.length || !actual.containsAll(keys)) {
    throw FormatException('$label has missing or unknown fields');
  }
}

Map<String, String> m3Bilingual(
  Object? value,
  String label,
  int maxBytes, {
  bool required = true,
}) {
  final map = m3Object(value, label);
  m3ExactKeys(map, const {'ar', 'en'}, label);
  final ar = m3String(map['ar'], '$label.ar', maxBytes: maxBytes).trim();
  final en = m3String(map['en'], '$label.en', maxBytes: maxBytes).trim();
  if (required && (ar.isEmpty || en.isEmpty)) {
    throw FormatException('$label is required in both languages');
  }
  return {'ar': ar, 'en': en};
}

int? m3OptionalInt(Object? value, int min, int max, String label) =>
    value == null ? null : m3IntRange(value, min, max, label);

bool m3DeepEquals(Object? a, Object? b) {
  if (identical(a, b)) return true;
  if (a is Map && b is Map) {
    if (a.length != b.length) return false;
    for (final entry in a.entries) {
      if (!b.containsKey(entry.key) ||
          !m3DeepEquals(entry.value, b[entry.key])) {
        return false;
      }
    }
    return true;
  }
  if (a is List && b is List) {
    if (a.length != b.length) return false;
    for (var i = 0; i < a.length; i++) {
      if (!m3DeepEquals(a[i], b[i])) return false;
    }
    return true;
  }
  return a == b;
}
