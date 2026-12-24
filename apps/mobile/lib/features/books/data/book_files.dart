import 'dart:async';
import 'dart:io';

import 'package:crypto/crypto.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;

import '../../../core/content/collection_downloads.dart';
import '../../downloads/data/download_usage.dart';
import '../../tafsir/data/tafsir_downloader.dart';
import '../domain/book.dart';

enum BookProblem { space, damaged, gone, network }

class BookException implements Exception {
  const BookException(this.problem);

  final BookProblem problem;

  @override
  String toString() => 'BookException(${problem.name})';
}

/// The folder of saved books, inside the app's own storage.
const booksFolder = 'books-v1';

final _ours = RegExp(r'^bk-[a-f0-9]{12}-[a-f0-9]{64}\.pdf(?:\.part)?$');

/// Saved book files. A file is kept under its book and its digest, and only
/// becomes readable after every byte was checked.
class BookFiles {
  BookFiles(this._root, this._client, {this.space = const DeviceTafsirSpace()});

  final Future<Directory> Function() _root;
  final http.Client _client;
  final TafsirSpace space;
  static const _timeout = Duration(seconds: 30);

  Future<Directory> _folder() async =>
      Directory('${(await _root()).path}/$booksFolder');

  Future<File> _file(Book book) async =>
      File('${(await _folder()).path}/${book.fileName}');

  /// The saved file of this very version, or null.
  Future<File?> saved(Book book) async {
    try {
      final file = await _file(book);
      return await file.exists() && await file.length() == book.bytes
          ? file
          : null;
    } on FileSystemException {
      return null;
    }
  }

  /// Downloads [book], going on from where an earlier attempt stopped.
  Future<File> download(
    Book book, {
    void Function(int received)? onProgress,
    bool Function()? stopped,
  }) async {
    if (await saved(book) case final file?) return file;
    final target = await _file(book);
    final part = File('${target.path}.part');
    await part.parent.create(recursive: true);
    var have = await part.exists() ? await part.length() : 0;
    if (have > book.bytes) {
      await part.delete();
      have = 0;
    }
    final free = await space.freeBytes(part.parent.path);
    // Room to spare, so the phone is never filled to its last byte.
    if (free != null && free < book.bytes - have + 8 * 1024 * 1024) {
      throw const BookException(BookProblem.space);
    }
    if (have < book.bytes) {
      await _receive(book, part, have, onProgress, stopped);
    }
    final digest = await sha256.bind(part.openRead()).first;
    if ('$digest' != book.sha256) {
      await part.delete();
      throw const BookException(BookProblem.damaged);
    }
    return part.rename(target.path);
  }

  Future<void> _receive(
    Book book,
    File part,
    int from,
    void Function(int received)? onProgress,
    bool Function()? stopped,
  ) async {
    final request = http.Request('GET', book.fileUrl)..followRedirects = false;
    if (from > 0) request.headers['Range'] = 'bytes=$from-';
    final http.StreamedResponse response;
    try {
      response = await _client.send(request).timeout(_timeout);
    } on Object {
      throw const BookException(BookProblem.network);
    }
    final goesOn = response.statusCode == 206;
    if (response.statusCode != 200 && !(goesOn && from > 0)) {
      await response.stream.listen(null).cancel();
      throw BookException(
        response.statusCode == 404 ? BookProblem.gone : BookProblem.network,
      );
    }
    var received = goesOn ? from : 0;
    final sink = part.openWrite(
      mode: goesOn ? FileMode.append : FileMode.write,
    );
    try {
      await for (final chunk in response.stream.timeout(_timeout)) {
        if (stopped?.call() ?? false) throw const DownloadStopped();
        received += chunk.length;
        // More than was promised: another file, whatever it begins with.
        if (received > book.bytes) break;
        sink.add(chunk);
        onProgress?.call(received);
      }
      await sink.flush();
    } on DownloadStopped {
      rethrow;
    } on FileSystemException {
      throw const BookException(BookProblem.space);
    } on Object {
      throw const BookException(BookProblem.network);
    } finally {
      await sink.close();
    }
    if (received > book.bytes) {
      await part.delete();
      throw const BookException(BookProblem.damaged);
    }
    // A connection that closed early leaves its part for the next attempt.
    if (received < book.bytes) throw const BookException(BookProblem.network);
  }

  Future<void> remove(Book book) async {
    final file = await _file(book);
    for (final each in [file, File('${file.path}.part')]) {
      if (await each.exists()) await each.delete();
    }
  }

  /// Deletes files of books that are not in [list], and of replaced versions.
  /// Call it only with a list that came from the server.
  Future<void> sweep(BookList list) async {
    final keep = {for (final book in list.books) book.fileName};
    try {
      final folder = await _folder();
      if (!await folder.exists()) return;
      await for (final entry in folder.list(followLinks: false)) {
        final name = entry.uri.pathSegments.last;
        if (entry is! File ||
            !_ours.hasMatch(name) ||
            keep.contains(name.replaceFirst(RegExp(r'\.part$'), ''))) {
          continue;
        }
        try {
          await entry.delete();
        } on FileSystemException {
          // In use now; the next look removes it.
        }
      }
    } on FileSystemException {
      // No folder to look in.
    }
  }
}

final bookFilesProvider = Provider<BookFiles>((ref) {
  final client = http.Client();
  ref.onDispose(client.close);
  return BookFiles(ref.watch(downloadRootProvider), client);
});
