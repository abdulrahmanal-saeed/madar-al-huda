import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

/// Draws the pages of a saved PDF.
abstract interface class BookPages {
  /// Throws when the file cannot be read as a book.
  Future<OpenBook> open(String path);
}

abstract interface class OpenBook {
  int get pages;

  /// A picture of page [index] (from 0), about [width] pixels wide.
  Future<Uint8List> draw(int index, int width);
  Future<void> close();
}

/// Android's own reader (`PdfRenderer`), so the app carries no PDF library.
final class DeviceBookPages implements BookPages {
  const DeviceBookPages();

  static const channel = MethodChannel('madar/books');

  @override
  Future<OpenBook> open(String path) async {
    final opened = await channel.invokeMapMethod<String, Object?>('open', {
      'path': path,
    });
    if (opened case {'id': final int id, 'pages': final int pages}
        when pages > 0) {
      return _DeviceBook(id, pages);
    }
    throw const FormatException('Not a readable book');
  }
}

final class _DeviceBook implements OpenBook {
  _DeviceBook(this._id, this.pages);

  final int _id;

  @override
  final int pages;

  @override
  Future<Uint8List> draw(int index, int width) async {
    final picture = await DeviceBookPages.channel.invokeMethod<Uint8List>(
      'draw',
      {'id': _id, 'page': index, 'width': width},
    );
    if (picture == null || picture.isEmpty) {
      throw const FormatException('Nothing was drawn');
    }
    return picture;
  }

  @override
  Future<void> close() =>
      DeviceBookPages.channel.invokeMethod<void>('close', {'id': _id});
}

final bookPagesProvider = Provider<BookPages>((_) => const DeviceBookPages());
