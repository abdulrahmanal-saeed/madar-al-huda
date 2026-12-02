// In-memory stand-ins for the hadith data, so widget tests need no database.
// All text is synthetic placeholder wording.
import 'package:madar_al_huda/features/hadith/data/hadeeth_enc.dart'
    show HadithDetail;
import 'package:madar_al_huda/features/hadith/data/hadith_app_data.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_repository.dart';
import 'package:madar_al_huda/features/hadith/data/local/hadith_content_store.dart';
import 'package:madar_al_huda/features/hadith/data/local/hadith_user_store.dart';
import 'package:madar_al_huda/features/hadith/data/packages/hadith_package.dart';
import 'package:madar_al_huda/features/hadith/data/packages/hadith_package_manager.dart'
    show HadithWithdrawnBook;
import 'package:madar_al_huda/features/hadith/domain/hadith_grade.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_records.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_review.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_search_text.dart';

const testBook = HadithBookInfo(
  id: 'test-book',
  packageId: 'test-book',
  title: LocalizedText(ar: 'كتاب اختبار', en: 'Test Book'),
  author: LocalizedText(ar: 'مؤلف اختبار', en: 'Test Author'),
  description: LocalizedText(ar: 'وصف اختبار', en: 'A test description'),
  hadithCount: 3,
  chapterCount: 2,
);

const testChapters = [
  HadithChapterInfo(
    id: 'ch1',
    bookId: 'test-book',
    title: LocalizedText(ar: 'باب أول', en: 'First chapter'),
    sortOrder: 1,
  ),
  HadithChapterInfo(
    id: 'ch2',
    bookId: 'test-book',
    parentId: 'ch1',
    title: LocalizedText(ar: 'باب فرعي', en: 'Sub chapter'),
    intro: LocalizedText(
      ar: 'مقدمة الباب الفرعي',
      en: 'Intro of the sub chapter',
    ),
    description: LocalizedText(
      ar: 'هداية الآيات',
      en: 'Guidance from the verses',
    ),
    quranRefs: [
      HadithQuranRef(surah: 2, from: 255),
      HadithQuranRef(surah: 1, from: 1, to: 7),
    ],
    sortOrder: 2,
  ),
];

const testSource = HadithSourceInfo(
  id: 'src',
  name: LocalizedText(ar: 'مصدر اختبار', en: 'Test publisher'),
  version: '2.0.0',
  redistribution: 'allowed',
  credit: LocalizedText(ar: 'مصدر اختبار', en: 'Test publisher'),
);

HadithRecord record(
  String id, {
  String? legacy,
  String ar = 'نص عربي',
  String en = 'English text',
  String titleAr = 'عنوان',
  String titleEn = 'Title',
  bool sparse = false,
  List<HadithGrading> gradings = const [],
}) => HadithRecord(
  stableId: id,
  packageId: 'test-book',
  legacyId: legacy,
  title: LocalizedText(ar: titleAr, en: titleEn),
  text: LocalizedText(ar: ar, en: sparse ? '' : en),
  narrator: sparse
      ? LocalizedText.empty
      : const LocalizedText(ar: 'راوٍ', en: 'A narrator'),
  takhrij: sparse
      ? LocalizedText.empty
      : const LocalizedText(ar: 'متفق عليه', en: 'Agreed upon'),
  explanation: sparse
      ? LocalizedText.empty
      : const LocalizedText(ar: 'شرح', en: 'An explanation'),
  translationSourceId: sparse ? '' : 'src',
  explanationSourceId: sparse ? '' : 'src',
  references: sparse
      ? const []
      : const [
          HadithReference(
            book: LocalizedText(ar: 'مرجع', en: 'Reference book'),
            number: '12',
          ),
        ],
  gradings: gradings,
  benefits: sparse
      ? const []
      : const [
          HadithBenefit(
            text: LocalizedText(ar: 'فائدة', en: 'A benefit'),
            sourceId: 'src',
          ),
        ],
  words: sparse
      ? const []
      : const [
          HadithWordMeaning(
            word: 'كلمة',
            meaning: LocalizedText(ar: 'معنى', en: 'A meaning'),
            sourceId: 'src',
          ),
        ],
  topics: sparse
      ? const []
      : const [
          HadithTopicInfo(
            id: 't1',
            title: LocalizedText(ar: 'موضوع', en: 'A topic'),
          ),
        ],
  entries: [
    const HadithEntry(
      id: 'e',
      hadithId: 'x',
      bookId: 'test-book',
      number: '1',
      order: 1,
    ),
  ],
  sources: sparse ? const [] : const [testSource],
);

final testRecords = <String, HadithRecord>{
  'hadeethenc:9001': record(
    'hadeethenc:9001',
    legacy: '9001',
    ar: 'نص أول عن النية',
    en: 'First text about intention',
    titleAr: 'النية',
    titleEn: 'Intention',
    gradings: const [
      HadithGrading(
        grade: LocalizedText(ar: 'صحيح', en: 'Authentic'),
        scholar: LocalizedText(ar: 'عالم أول', en: 'First scholar'),
      ),
      HadithGrading(
        grade: LocalizedText(ar: 'ضعيف', en: 'Weak'),
        scholar: LocalizedText(ar: 'عالم ثان', en: 'Second scholar'),
      ),
    ],
  ),
  'mh:two': record(
    'mh:two',
    ar: 'نص ثان عن الصلاة',
    en: 'Second text about prayer',
    titleAr: 'الصلاة',
    titleEn: 'Prayer',
    gradings: const [
      HadithGrading(
        grade: LocalizedText(ar: 'حسن', en: 'Good'),
        scholar: LocalizedText(ar: 'عالم', en: 'A scholar'),
      ),
    ],
  ),
  'mh:sparse': record(
    'mh:sparse',
    ar: 'نص مختصر',
    titleAr: '',
    titleEn: '',
    sparse: true,
  ),
};

final testEntries = [
  const HadithEntry(
    id: 'e1',
    hadithId: 'hadeethenc:9001',
    bookId: 'test-book',
    chapterId: 'ch1',
    number: '1',
    order: 1,
    title: LocalizedText(ar: 'النية', en: 'Intention'),
  ),
  const HadithEntry(
    id: 'e2',
    hadithId: 'mh:two',
    bookId: 'test-book',
    chapterId: 'ch1',
    number: '2',
    order: 2,
    title: LocalizedText(ar: 'الصلاة', en: 'Prayer'),
  ),
  const HadithEntry(
    id: 'e3',
    hadithId: 'mh:sparse',
    bookId: 'test-book',
    chapterId: 'ch2',
    number: '3',
    order: 3,
    preview: LocalizedText(ar: 'نص مختصر'),
  ),
];

class FakeHadithRepository implements HadithRepository {
  FakeHadithRepository({this.installed = true});
  final bool installed;

  @override
  Future<List<HadithBookInfo>> books() async => installed ? [testBook] : [];

  @override
  Future<HadithBookInfo?> book(String id) async =>
      installed && id == testBook.id ? testBook : null;

  @override
  Future<bool> isInstalled(String bookId) async =>
      installed && bookId == testBook.id;

  @override
  Future<List<HadithChapterInfo>> chapters(String bookId) async =>
      installed ? testChapters : [];

  @override
  Future<List<HadithEntry>> entries(
    String bookId, {
    String? chapterId,
    int offset = 0,
    int limit = 50,
  }) async => [
    for (final e in testEntries)
      if (chapterId == null || e.chapterId == chapterId) e,
  ];

  @override
  Future<HadithRecord?> hadith(String stableId) async => testRecords[stableId];

  @override
  Future<int> entryCount(String bookId, {String? chapterId}) async => [
    for (final e in testEntries)
      if (chapterId == null || e.chapterId == chapterId) e,
  ].length;

  @override
  Future<int?> entryIndex(
    String bookId,
    String stableId, {
    String? chapterId,
  }) async {
    final rows = [
      for (final e in testEntries)
        if (chapterId == null || e.chapterId == chapterId) e,
    ];
    final index = rows.indexWhere((e) => e.hadithId == stableId);
    return index < 0 ? null : index;
  }

  @override
  Future<List<String>> bookHadithIds(String bookId) async => [
    for (final e in testEntries) e.hadithId,
  ];

  @override
  Future<List<({String stableId, LocalizedText title})>> related(
    String stableId,
  ) async => stableId == 'hadeethenc:9001'
      ? [(stableId: 'mh:two', title: testRecords['mh:two']!.title)]
      : [];

  @override
  Future<HadithDetail> detail({
    required String language,
    required String legacyId,
  }) => throw StateError('online path is not used here');

  @override
  Future<HadithSearchPage> search(HadithQuery query) async {
    final terms = hadithSearchTerms(query.text);
    final hits = <HadithSearchHit>[];
    for (final r in testRecords.values) {
      final haystack = normalizeHadithSearch(
        '${r.title.ar} ${r.title.en} ${r.text.ar} ${r.text.en}',
      );
      if (terms.isEmpty ||
          !terms.every(
            (t) => haystack.split(' ').any((w) => w.startsWith(t)),
          )) {
        continue;
      }
      if (query.gradeTone != null &&
          readHadithGrade(r.gradings.firstOrNull?.grade.ar ?? '').tone.name !=
              query.gradeTone) {
        continue;
      }
      hits.add(
        HadithSearchHit(
          stableId: r.stableId,
          title: r.title,
          snippet: r.text,
          score: 1,
        ),
      );
    }
    return HadithSearchPage(
      hits: hits.take(query.limit).toList(),
      total: hits.length,
      offset: 0,
    );
  }
}

class FakeProgressStore implements HadithProgressStore {
  final Map<String, HadithProgress> _progress = {};
  final Map<String, HadithReadingPosition> _positions = {};
  String? latestBook;

  @override
  Future<HadithProgress> progress(String stableId) async =>
      _progress[stableId] ?? HadithProgress(stableId: stableId);

  HadithProgress _edit(
    String id, {
    bool? favorite,
    bool? bookmarked,
    HadithReadStatus? read,
    HadithMemorization? memorization,
    DateTime? reviewAt,
    bool clearReview = false,
    int? reviewLevel,
    DateTime? lastReadAt,
  }) {
    final p = _progress[id] ?? HadithProgress(stableId: id);
    return _progress[id] = HadithProgress(
      stableId: id,
      favorite: favorite ?? p.favorite,
      bookmarked: bookmarked ?? p.bookmarked,
      read: read ?? p.read,
      memorization: memorization ?? p.memorization,
      lastReadAt: lastReadAt ?? p.lastReadAt,
      reviewAt: clearReview ? null : (reviewAt ?? p.reviewAt),
      reviewLevel: reviewLevel ?? p.reviewLevel,
    );
  }

  @override
  Future<List<HadithProgress>> favorites() async => [
    for (final p in _progress.values)
      if (p.favorite) p,
  ];

  @override
  Future<void> setFavorite(String stableId, {required bool value}) async {
    _edit(stableId, favorite: value);
  }

  @override
  Future<void> setBookmarked(String stableId, {required bool value}) async {
    _edit(stableId, bookmarked: value);
  }

  @override
  Future<void> setRead(
    String stableId,
    HadithReadStatus status, {
    DateTime? at,
  }) async {
    _edit(stableId, read: status, lastReadAt: at ?? DateTime.now());
  }

  @override
  Future<void> setMemorization(
    String stableId,
    HadithMemorization status, {
    DateTime? reviewAt,
    DateTime? now,
  }) async {
    final at = now ?? DateTime.now();
    final level = status == HadithMemorization.memorized ? 2 : 0;
    _edit(
      stableId,
      memorization: status,
      reviewLevel: level,
      clearReview:
          status == HadithMemorization.none ||
          status == HadithMemorization.planned,
      reviewAt: switch (status) {
        HadithMemorization.learning => reviewAt ?? dueAfter(0, at),
        HadithMemorization.memorized => reviewAt ?? dueAfter(level, at),
        _ => null,
      },
    );
  }

  @override
  Future<void> recordReview(
    String stableId, {
    required bool remembered,
    DateTime? now,
  }) async {
    final at = now ?? DateTime.now();
    final next = hadithNextReview(
      level: (await progress(stableId)).reviewLevel,
      remembered: remembered,
      now: at,
    );
    _edit(
      stableId,
      memorization: next.level >= hadithTopReviewLevel - 1 && remembered
          ? HadithMemorization.memorized
          : HadithMemorization.learning,
      reviewLevel: next.level,
      reviewAt: next.due,
    );
  }

  @override
  Future<List<HadithProgress>> memorizationList(
    Set<HadithMemorization> states,
  ) async => [
    for (final p in _progress.values)
      if (states.contains(p.memorization)) p,
  ];

  @override
  Future<List<HadithProgress>> dueForReview(DateTime now) async => [
    for (final p in _progress.values)
      if ((p.memorization == HadithMemorization.learning ||
              p.memorization == HadithMemorization.memorized) &&
          hadithIsDue(p.reviewAt, now))
        p,
  ];

  @override
  Future<List<HadithProgress>> readList({int limit = 200}) async => [
    for (final p in _progress.values)
      if (p.read == HadithReadStatus.read) p,
  ];

  @override
  Future<void> setReadingPosition(
    String bookId,
    String stableId, {
    String? entryId,
  }) async {
    _positions[bookId] = (bookId: bookId, stableId: stableId, entryId: entryId);
    latestBook = bookId;
  }

  @override
  Future<HadithReadingPosition?> readingPosition(String bookId) async =>
      _positions[bookId];

  @override
  Future<HadithReadingPosition?> latestReadingPosition() async =>
      latestBook == null ? null : _positions[latestBook];

  @override
  Future<int> readCount(Iterable<String> stableIds) async => [
    for (final id in stableIds)
      if (_progress[id]?.read == HadithReadStatus.read) id,
  ].length;
}

class FakePackages implements HadithPackages {
  FakePackages({
    this.listed = const [],
    this.failList = false,
    this.failInstall = false,
    this.withdrawnByServer = const [],
    Map<String, String>? installed,
  }) : versions = {...?installed};

  /// Packages the pretend server lists as withdrawn.
  final List<HadithWithdrawal> withdrawnByServer;

  List<HadithManifestEntry> listed;
  bool failList;
  bool failInstall;
  final Map<String, String> versions;
  final installs = <String>[];
  final removals = <String>[];

  @override
  Future<HadithManifest> manifest({Future<void>? abortTrigger}) async {
    if (failList) throw StateError('offline');
    return HadithManifest(listed, withdrawn: withdrawnByServer);
  }

  @override
  Future<List<InstalledHadithPackage>> installed() async => [
    for (final e in versions.entries)
      InstalledHadithPackage(
        id: e.key,
        version: e.value,
        sha256: 'x',
        bytes: 1,
        title: const LocalizedText(ar: 'كتاب اختبار', en: 'Test Book'),
        bundled: false,
        installedAt: '2026-11-30T00:00:00Z',
      ),
  ];

  @override
  Future<void> install(
    HadithManifestEntry entry,
    HadithManifest manifest, {
    void Function(int received, int total)? onProgress,
    Future<void>? abortTrigger,
  }) async {
    onProgress?.call(entry.bytes ~/ 2, entry.bytes);
    if (failInstall) throw StateError('offline');
    installs.add(entry.id);
    versions[entry.id] = entry.version;
  }

  @override
  Future<List<HadithWithdrawnBook>> applyWithdrawals(
    HadithManifest manifest,
  ) async {
    final removed = <HadithWithdrawnBook>[];
    for (final item in manifest.withdrawn) {
      // By book AND version: another installed version stays.
      if (versions[item.id] == item.version) {
        versions.remove(item.id);
        removals.add(item.id);
        removed.add(
          HadithWithdrawnBook(
            id: item.id,
            title: const LocalizedText(ar: 'كتاب اختبار', en: 'Test Book'),
            replacement: manifest.packages.any((p) => p.id == item.id),
          ),
        );
      }
    }
    return removed;
  }

  @override
  Future<void> remove(String packageId) async {
    removals.add(packageId);
    versions.remove(packageId);
  }
}

HadithManifestEntry listing({
  String id = 'test-book',
  String version = '1.0.0',
  int bytes = 2 * 1024 * 1024,
}) => HadithManifestEntry(
  id: id,
  version: version,
  bytes: bytes,
  sha256: 'a' * 64,
  url: Uri.parse('https://example.test/p.pkg'),
  title: const LocalizedText(ar: 'كتاب اختبار', en: 'Test Book'),
);

/// [base] with a narrator id, as an installed record can carry.
HadithRecord withNarrator(HadithRecord base) => HadithRecord(
  stableId: base.stableId,
  packageId: base.packageId,
  title: base.title,
  text: base.text,
  narratorId: 'companion:abu-hurayra',
  narrator: const LocalizedText(ar: 'راو', en: 'A narrator'),
);
