/// Words the owner wrote in both languages.
typedef BookText = ({String ar, String en});

extension BookTextLanguage on BookText {
  String inLanguage(String language) => language == 'ar' ? ar : en;
}

/// A PDF book the owner published from the dashboard («مكتبة الكتب»).
class Book {
  const Book({
    required this.id,
    required this.title,
    required this.author,
    required this.about,
    required this.category,
    required this.language,
    required this.pages,
    required this.bytes,
    required this.sha256,
    required this.holder,
    this.cover,
  });

  final String id;
  final BookText title;
  final BookText author;
  final BookText about;
  final String category;

  /// The language the book itself is written in: `ar` or `en`.
  final String language;
  final int pages;
  final int bytes;

  /// The digest of the whole file. A corrected file has another one.
  final String sha256;

  /// Who holds the right to the book, shown under it.
  final String holder;

  /// The version of its cover, or null when it has none.
  final String? cover;

  /// The name of the saved file. Another file of the same book has another.
  String get fileName => '$id-$sha256.pdf';

  Uri get fileUrl => _address({'feed': 'book', 'id': id, 'v': sha256});

  Uri? get coverUrl => cover == null
      ? null
      : _address({'feed': 'book-cover', 'id': id, 'v': cover!});
}

/// The published books and the names of their categories.
class BookList {
  const BookList({this.books = const [], this.categories = const {}});

  final List<Book> books;
  final Map<String, BookText> categories;

  Book? find(String id) => books.where((book) => book.id == id).firstOrNull;
}

Uri _address(Map<String, String> query) =>
    Uri.https('quran.abdulrahmanalsaeed.com', '/admin/', query);

final booksFeedUrl = _address({'feed': 'books'});

/// The largest file and the most pages the dashboard accepts.
const maxBookBytes = 100 * 1024 * 1024;
const maxBookPages = 5000;

final _id = RegExp(r'^bk-[a-f0-9]{12}$');
final _digest = RegExp(r'^[a-f0-9]{64}$');
final _coverVersion = RegExp(r'^[a-f0-9]{16}$');

BookText? _text(Object? raw) => switch (raw) {
  {'ar': final String ar, 'en': final String en}
      when ar.trim().isNotEmpty && en.trim().isNotEmpty =>
    (ar: ar, en: en),
  _ => null,
};

/// Reads the feed. A list this version does not know throws, so the last good
/// one stays; a single book it cannot trust is left out.
BookList parseBooks(Object? raw) {
  if (raw is! Map || raw['version'] != 1 || raw['books'] is! List) {
    throw const FormatException('Unknown books feed');
  }
  final names = raw['categories'];
  final categories = <String, BookText>{
    if (names is Map)
      for (final MapEntry(:key, :value) in names.entries)
        if (key is String) key: ?_text(value),
  };
  final seen = <String>{};
  final books = <Book>[];
  for (final row in (raw['books'] as List).whereType<Map<Object?, Object?>>()) {
    if ((row, row['rights']) case (
      {
        'id': final String id,
        'category': final String category,
        'language': final String language,
        'pages': final int pages,
        'bytes': final int bytes,
        'sha256': final String sha256,
      },
      {'holder': final String holder},
    )) {
      final title = _text(row['title']);
      final author = _text(row['author']);
      final about = _text(row['about']);
      if (title == null ||
          author == null ||
          about == null ||
          holder.trim().isEmpty ||
          !_id.hasMatch(id) ||
          !_digest.hasMatch(sha256) ||
          !const {'ar', 'en'}.contains(language) ||
          pages < 1 ||
          pages > maxBookPages ||
          bytes < 1 ||
          bytes > maxBookBytes ||
          !seen.add(id)) {
        continue;
      }
      final cover = row['cover'];
      books.add(
        Book(
          id: id,
          title: title,
          author: author,
          about: about,
          category: category,
          language: language,
          pages: pages,
          bytes: bytes,
          sha256: sha256,
          holder: holder,
          cover: cover is String && _coverVersion.hasMatch(cover)
              ? cover
              : null,
        ),
      );
    }
  }
  return BookList(
    books: List.unmodifiable(books),
    categories: Map.unmodifiable(categories),
  );
}
