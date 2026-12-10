typedef WidgetContentItem = ({
  String title,
  String text,
  String source,
  Uri? url,
});

/// A published content list for one placement. Old feeds have no list.
class WidgetContentPanel {
  const WidgetContentPanel.empty() : this._(false, const []);

  const WidgetContentPanel._(this.daily, this._items);

  factory WidgetContentPanel.fromJson(Object? data) {
    if (data is! Map || data['items'] is! List) {
      return const WidgetContentPanel.empty();
    }
    final rows = [
      for (final row in (data['items'] as List).take(25))
        if (row is Map &&
            (_field(row, 'text_ar').isNotEmpty ||
                _field(row, 'text_en').isNotEmpty))
          Map<Object?, Object?>.unmodifiable(row),
    ];
    return WidgetContentPanel._(
      data['mode'] == 'daily',
      List.unmodifiable(rows),
    );
  }

  final bool daily;
  final List<Map<Object?, Object?>> _items;

  bool get isEmpty => _items.isEmpty;

  static String _field(Map<Object?, Object?> row, String key) {
    final value = row[key];
    return value is String ? value.trim() : '';
  }

  static WidgetContentItem _localize(
    Map<Object?, Object?> row,
    String language,
  ) {
    final primary = language == 'ar' ? 'ar' : 'en';
    final fallback = primary == 'ar' ? 'en' : 'ar';
    String text(String key) {
      final preferred = _field(row, '${key}_$primary');
      return preferred.isNotEmpty ? preferred : _field(row, '${key}_$fallback');
    }

    final url = Uri.tryParse(_field(row, 'url'));
    return (
      title: text('title'),
      text: text('text'),
      source: text('source'),
      url:
          url != null &&
              url.scheme == 'https' &&
              url.host.isNotEmpty &&
              url.userInfo.isEmpty
          ? url
          : null,
    );
  }

  WidgetContentItem? itemFor(DateTime today, String language) {
    if (isEmpty) return null;
    final localDay = DateTime.utc(today.year, today.month, today.day);
    final dayNumber = localDay.difference(DateTime.utc(1970)).inDays;
    return _localize(_items[daily ? dayNumber % _items.length : 0], language);
  }

  /// Payload for Android to rotate through the content while the app is closed.
  Map<String, Object?> snapshot(String language) => {
    'daily': daily,
    'items': _items
        .map((row) {
          final item = _localize(row, language);
          return {
            'title': item.title,
            'text': item.text,
            'source': item.source,
          };
        })
        .toList(growable: false),
  };
}
