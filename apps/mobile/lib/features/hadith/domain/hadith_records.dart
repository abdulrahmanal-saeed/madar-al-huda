/// Hadith encyclopedia records as the app reads them from installed packages.
///
/// Every text is stored exactly as published. Missing fields are empty and
/// hidden by the UI; nothing here is ever filled with generated content.
library;

/// A text in Arabic and English. Either side may be empty.
final class LocalizedText {
  const LocalizedText({this.ar = '', this.en = ''});

  static const empty = LocalizedText();

  final String ar;
  final String en;

  bool get isEmpty => ar.isEmpty && en.isEmpty;
  bool get isNotEmpty => !isEmpty;

  /// The text in [language]; English falls back to Arabic when untranslated.
  String pick(String language) => language == 'ar' || en.isEmpty ? ar : en;

  /// The text in [language] only, without falling back.
  String exactly(String language) => language == 'ar' ? ar : en;

  static LocalizedText of(String? ar, String? en) =>
      LocalizedText(ar: ar ?? '', en: en ?? '');
}

/// Where a group of fields came from, and how it must be credited.
final class HadithSourceInfo {
  const HadithSourceInfo({
    required this.id,
    required this.name,
    this.publisher = '',
    this.url = '',
    this.license = '',
    this.version = '',
    this.redistribution = 'unknown',
    this.modification = 'unknown',
    this.credit = LocalizedText.empty,
  });

  final String id;
  final LocalizedText name;
  final String publisher;
  final String url;
  final String license;
  final String version;

  /// `allowed`, `restricted` or `unknown`. Only `allowed` can be installed.
  final String redistribution;

  /// `allowed`, `forbidden` or `unknown`.
  final String modification;
  final LocalizedText credit;
}

final class HadithBookInfo {
  const HadithBookInfo({
    required this.id,
    required this.packageId,
    required this.title,
    this.slug = '',
    this.author = LocalizedText.empty,
    this.description = LocalizedText.empty,
    this.edition = '',
    this.coverUrl = '',
    this.sortOrder = 0,
    this.hadithCount = 0,
    this.chapterCount = 0,
  });

  final String id;
  final String packageId;
  final String slug;
  final LocalizedText title;
  final LocalizedText author;
  final LocalizedText description;
  final String edition;
  final String coverUrl;
  final int sortOrder;

  /// Counted from the installed entries, never a fixed number.
  final int hadithCount;
  final int chapterCount;
}

/// A verse range a chapter's introduction refers to.
final class HadithQuranRef {
  const HadithQuranRef({required this.surah, required this.from, int? to})
    : to = to ?? from;
  final int surah;
  final int from;
  final int to;

  @override
  bool operator ==(Object other) =>
      other is HadithQuranRef &&
      other.surah == surah &&
      other.from == from &&
      other.to == to;

  @override
  int get hashCode => Object.hash(surah, from, to);
}

final class HadithChapterInfo {
  const HadithChapterInfo({
    required this.id,
    required this.bookId,
    required this.title,
    this.parentId,
    this.description = LocalizedText.empty,
    this.intro = LocalizedText.empty,
    this.quranRefs = const [],
    this.sortOrder = 0,
  });

  final String id;
  final String bookId;
  final String? parentId;
  final LocalizedText title;
  final LocalizedText description;

  /// Verses the introduction refers to, read from the source's own markers.
  final List<HadithQuranRef> quranRefs;

  /// Introductory verses or text of the chapter, when a licensed source has it.
  final LocalizedText intro;
  final int sortOrder;
}

/// A hadith's place in one book, with that book's number and wording.
final class HadithEntry {
  const HadithEntry({
    required this.id,
    required this.hadithId,
    required this.bookId,
    required this.number,
    required this.order,
    this.chapterId,
    this.edition = '',
    this.text = LocalizedText.empty,
    this.title = LocalizedText.empty,
    this.preview = LocalizedText.empty,
  });

  final String id;
  final String hadithId;
  final String bookId;
  final String? chapterId;

  /// The edition's own numbering, kept as text ("12", "12a").
  final String number;
  final int order;
  final String edition;

  /// Wording specific to this book, when it differs from the hadith record.
  final LocalizedText text;

  /// The hadith's title, filled in by list queries.
  final LocalizedText title;

  /// The hadith's full text, filled in by list queries for a fallback label.
  final LocalizedText preview;
}

final class HadithReference {
  const HadithReference({
    this.book = LocalizedText.empty,
    this.author = LocalizedText.empty,
    this.chapter = '',
    this.number = '',
    this.volume = '',
    this.page = '',
    this.edition = '',
    this.url = '',
  });

  final LocalizedText book;
  final LocalizedText author;
  final String chapter;
  final String number;
  final String volume;
  final String page;
  final String edition;
  final String url;
}

/// One scholar's grading, verbatim. A hadith may have several.
final class HadithGrading {
  const HadithGrading({
    required this.grade,
    this.scholar = LocalizedText.empty,
    this.reference = '',
    this.notes = '',
    this.reviewedAt = '',
    this.sourceId = '',
  });

  final LocalizedText grade;
  final LocalizedText scholar;
  final String reference;
  final String notes;
  final String reviewedAt;
  final String sourceId;
}

final class HadithBenefit {
  const HadithBenefit({required this.text, this.sourceId = ''});
  final LocalizedText text;
  final String sourceId;
}

final class HadithWordMeaning {
  const HadithWordMeaning({
    required this.word,
    required this.meaning,
    this.sourceId = '',
  });

  final String word;
  final LocalizedText meaning;
  final String sourceId;
}

final class HadithTopicInfo {
  const HadithTopicInfo({
    required this.id,
    required this.title,
    this.parentId,
    this.sortOrder = 0,
  });

  final String id;
  final String? parentId;
  final LocalizedText title;
  final int sortOrder;
}

/// What a relationship points at. The wire names are the server's.
enum HadithTargetType {
  quranVerse('quran_verse'),
  tafsir('tafsir'),
  fiqhIssue('fiqh_issue'),
  adhkar('adhkar'),
  hisn('hisn'),
  merit('merit'),
  article('article'),
  lesson('lesson'),
  quiz('quiz'),
  nameOfAllah('name_of_allah'),
  seerahEpisode('seerah_episode'),
  companionStory('companion_story'),
  hadith('hadith');

  const HadithTargetType(this.wire);
  final String wire;

  /// Null for a type this app version does not know: such a link is left out,
  /// never guessed at.
  static HadithTargetType? fromWire(String? wire) =>
      values.where((t) => t.wire == wire).firstOrNull;
}

/// How a relationship links its hadith to the target.
enum HadithRelationType {
  exactNarration('exact_narration'),
  excerpt('excerpt'),
  relatedNarration('related_narration'),
  supportingEvidence('supporting_evidence'),
  thematic('thematic');

  const HadithRelationType(this.wire);
  final String wire;

  static HadithRelationType? fromWire(String? wire) =>
      values.where((t) => t.wire == wire).firstOrNull;
}

/// What supports a relationship: a source, a reference, an editorial note.
final class HadithRelationEvidence {
  const HadithRelationEvidence({
    this.sourceId = '',
    this.reference = '',
    this.note = LocalizedText.empty,
  });

  final String sourceId;
  final String reference;
  final LocalizedText note;
}

/// A verified link from a hadith to other content, approved and published by
/// a person. Links are never inferred from similar wording.
final class HadithRelationship {
  const HadithRelationship({
    required this.id,
    required this.hadithId,
    required this.targetType,
    required this.targetId,
    required this.relationType,
    this.description = LocalizedText.empty,
    this.evidence = const [],
    this.targetLabel = LocalizedText.empty,
    this.locator = const {},
    this.revision = 1,
  });

  /// `rel-<24 hex>`, derived from the hadith, target and relation type.
  final String id;
  final String hadithId;
  final HadithTargetType targetType;
  final String targetId;
  final HadithRelationType relationType;
  final LocalizedText description;
  final List<HadithRelationEvidence> evidence;

  /// The target's title when the server knew it; may be empty.
  final LocalizedText targetLabel;

  /// Extra facts the app needs to open the exact item (for a library episode:
  /// its `season` id and `episode` number). Empty for most targets.
  final Map<String, String> locator;
  final int revision;
}

typedef HadithEditorialReference = ({String sourceId, String citation});
typedef HadithEditorialNarrator = ({
  String id,
  LocalizedText name,
  String role,
  String? variantId,
  List<HadithEditorialReference> references,
});
typedef HadithGlossaryTerm = ({
  String id,
  String word,
  LocalizedText meaning,
  String sourceId,
  List<HadithEditorialReference> references,
});
typedef HadithEditorialWarning = ({
  String id,
  String type,
  LocalizedText note,
  List<HadithEditorialReference> references,
});

enum HadithEnrichmentType {
  explanation('explanation'),
  benefit('benefit'),
  parallelNarration('parallel_narration'),
  takhrij('takhrij'),
  grading('grading'),
  translationClarification('translation_clarification');

  const HadithEnrichmentType(this.wireName);
  final String wireName;
}

typedef HadithEnrichment = ({
  String id,
  HadithEnrichmentType type,
  LocalizedText text,
  String origin,
  String? usage,
  List<String> materialSourceIds,
  String? scope,
  String? parallelId,
  LocalizedText? scholar,
  List<LocalizedText> narrators,
  List<HadithEditorialReference> references,
});

/// Reviewed annotations carried only by published records and packages.
final class HadithEditorial {
  const HadithEditorial({
    this.narrators = const [],
    this.glossary = const [],
    this.warnings = const [],
    this.enrichment = const [],
  });

  final List<HadithEditorialNarrator> narrators;
  final List<HadithGlossaryTerm> glossary;
  final List<HadithEditorialWarning> warnings;
  final List<HadithEnrichment> enrichment;

  Iterable<String> get sourceIds sync* {
    for (final item in narrators) {
      yield* item.references.map((r) => r.sourceId);
    }
    for (final item in glossary) {
      yield item.sourceId;
      yield* item.references.map((r) => r.sourceId);
    }
    for (final item in warnings) {
      yield* item.references.map((r) => r.sourceId);
    }
    for (final item in enrichment) {
      yield* item.references.map((r) => r.sourceId);
    }
  }

  factory HadithEditorial.fromJson(Map<String, Object?> json) {
    String text(Object? value) {
      if (value is! String || value.trim().isEmpty) {
        throw const FormatException('Missing editorial text');
      }
      return value;
    }

    LocalizedText pair(Object? value) {
      if (value is! Map<Object?, Object?>) {
        throw const FormatException('Missing editorial translation');
      }
      return LocalizedText(ar: text(value['ar']), en: text(value['en']));
    }

    List<Map<Object?, Object?>> rows(Object? value) {
      if (value == null) return const [];
      if (value is! List ||
          value.length > 100 ||
          value.any((row) => row is! Map<Object?, Object?>)) {
        throw const FormatException('Invalid editorial list');
      }
      return value.cast<Map<Object?, Object?>>();
    }

    List<HadithEditorialReference> references(Object? value) {
      final items = rows(value);
      if (items.isEmpty || items.length > 20) {
        throw const FormatException(
          'Missing or excessive editorial references',
        );
      }
      return [
        for (final row in items)
          (sourceId: text(row['sourceId']), citation: text(row['citation'])),
      ];
    }

    String oneOf(Object? value, Set<String> allowed) {
      if (value is! String || !allowed.contains(value)) {
        throw const FormatException('Unknown editorial role or warning');
      }
      return value;
    }

    final enrichment = <HadithEnrichment>[];
    final ids = <String>{};
    for (final row in rows(json['editorialEnrichment'])) {
      final id = text(row['id']);
      if (!ids.add(id)) throw const FormatException('Duplicate enrichment ID');
      final type = HadithEnrichmentType.values.firstWhere(
        (type) => type.wireName == row['type'],
        orElse: () => throw const FormatException('Unknown enrichment type'),
      );
      final refs = references(row['references']);
      final origin = oneOf(row['origin'], const {
        'madar_original',
        'third_party',
      });
      final rawSources = row['materialSourceIds'] ?? const [];
      if (rawSources is! List || rawSources.length > 20) {
        throw const FormatException('Invalid material sources');
      }
      final sources = rawSources.map(text).toList();
      final usage = row['usage'] == null
          ? null
          : oneOf(row['usage'], const {'verbatim', 'adapted'});
      final thirdParty = origin == 'third_party';
      if (thirdParty != (usage != null) ||
          thirdParty != sources.isNotEmpty ||
          sources.any((source) => !refs.any((ref) => ref.sourceId == source))) {
        throw const FormatException('Invalid enrichment provenance');
      }
      final scope = row['scope'] == null
          ? null
          : oneOf(row['scope'], const {
              'collection_chain',
              'parallel_narration',
            });
      final parallelId = row['parallelId'] == null
          ? null
          : text(row['parallelId']);
      final scholar = row['scholar'] == null ? null : pair(row['scholar']);
      final isGrading = type == HadithEnrichmentType.grading;
      if (isGrading != (scope != null) ||
          isGrading != (scholar != null) ||
          (scope == 'parallel_narration') != (parallelId != null)) {
        throw const FormatException('Invalid grading scope');
      }
      final narrators = rows(row['narrators']).map(pair).toList();
      if (narrators.length > 20 ||
          (row.containsKey('narrators') &&
              type != HadithEnrichmentType.parallelNarration)) {
        throw const FormatException('Invalid parallel narrators');
      }
      enrichment.add((
        id: id,
        type: type,
        text: pair(row['text']),
        origin: origin,
        usage: usage,
        materialSourceIds: sources,
        scope: scope,
        parallelId: parallelId,
        scholar: scholar,
        narrators: narrators,
        references: refs,
      ));
    }
    final parallelIds = {
      for (final item in enrichment)
        if (item.type == HadithEnrichmentType.parallelNarration) item.id,
    };
    if (enrichment.any(
      (item) =>
          item.parallelId != null && !parallelIds.contains(item.parallelId),
    )) {
      throw const FormatException('Unresolved parallel narration');
    }

    return HadithEditorial(
      enrichment: enrichment,
      narrators: [
        for (final row in rows(json['editorialNarrators']))
          (
            id: text(row['id']),
            name: pair(row['name']),
            role: oneOf(row['role'], const {'companion', 'transmitter'}),
            variantId: row['variantId'] == null ? null : text(row['variantId']),
            references: references(row['sourceReferences']),
          ),
      ],
      glossary: [
        for (final row in rows(json['editorialGlossary']))
          (
            id: text(row['id']),
            word: text(row['word']),
            meaning: pair(row['meaning']),
            sourceId: text(row['sourceId']),
            references: references(row['references']),
          ),
      ],
      warnings: [
        for (final row in rows(json['editorialWarnings']))
          (
            id: text(row['id']),
            type: oneOf(row['type'], const {
              'disputed_authenticity',
              'attribution_discrepancy',
              'translation_discrepancy',
              'qudsi_classification_unverified',
            }),
            note: pair(row['note']),
            references: references(row['references']),
          ),
      ],
    );
  }

  Map<String, Object?> toJson() {
    Map<String, String> pair(LocalizedText value) => {
      'ar': value.ar,
      'en': value.en,
    };
    List<Map<String, String>> refs(List<HadithEditorialReference> list) => [
      for (final r in list) {'sourceId': r.sourceId, 'citation': r.citation},
    ];
    return {
      if (narrators.isNotEmpty)
        'editorialNarrators': [
          for (final n in narrators)
            {
              'id': n.id,
              'name': pair(n.name),
              'role': n.role,
              'variantId': n.variantId,
              'sourceReferences': refs(n.references),
            },
        ],
      if (glossary.isNotEmpty)
        'editorialGlossary': [
          for (final g in glossary)
            {
              'id': g.id,
              'word': g.word,
              'meaning': pair(g.meaning),
              'sourceId': g.sourceId,
              'references': refs(g.references),
            },
        ],
      if (enrichment.isNotEmpty)
        'editorialEnrichment': [
          for (final item in enrichment)
            {
              'id': item.id,
              'type': item.type.wireName,
              'text': pair(item.text),
              'origin': item.origin,
              'references': refs(item.references),
              if (item.usage != null) 'usage': item.usage,
              if (item.materialSourceIds.isNotEmpty)
                'materialSourceIds': item.materialSourceIds,
              if (item.scope != null) 'scope': item.scope,
              if (item.parallelId != null) 'parallelId': item.parallelId,
              if (item.scholar case final scholar?) 'scholar': pair(scholar),
              if (item.narrators.isNotEmpty)
                'narrators': item.narrators.map(pair).toList(),
            },
        ],
      if (warnings.isNotEmpty)
        'editorialWarnings': [
          for (final w in warnings)
            {
              'id': w.id,
              'type': w.type,
              'note': pair(w.note),
              'references': refs(w.references),
            },
        ],
    };
  }
}

/// A complete hadith record from an installed package.
final class HadithRecord {
  const HadithRecord({
    required this.stableId,
    required this.packageId,
    required this.text,
    this.legacyId,
    this.revision = 1,
    this.title = LocalizedText.empty,
    this.intro = LocalizedText.empty,
    this.narratorId,
    this.narrator = LocalizedText.empty,
    this.isnad = '',
    this.explanation = LocalizedText.empty,
    this.editorNote = LocalizedText.empty,
    this.editorial = const HadithEditorial(),
    this.takhrij = LocalizedText.empty,
    this.textSourceId = '',
    this.translationSourceId = '',
    this.explanationSourceId = '',
    this.sourceVersion = '',
    this.updatedAt = '',
    this.references = const [],
    this.gradings = const [],
    this.benefits = const [],
    this.words = const [],
    this.topics = const [],
    this.entries = const [],
    this.sources = const [],
    this.relationships = const [],
  });

  final String stableId;
  final String packageId;
  final String? legacyId;
  final int revision;
  final LocalizedText title;
  final LocalizedText text;
  final LocalizedText intro;
  final String? narratorId;
  final LocalizedText narrator;
  final String isnad;
  final LocalizedText explanation;

  /// A note written by the Madar team, kept apart from imported text.
  final LocalizedText editorNote;
  final HadithEditorial editorial;

  /// Takhrij wording such as «متفق عليه»; never a grade.
  final LocalizedText takhrij;
  final String textSourceId;
  final String translationSourceId;
  final String explanationSourceId;
  final String sourceVersion;
  final String updatedAt;
  final List<HadithReference> references;
  final List<HadithGrading> gradings;
  final List<HadithBenefit> benefits;
  final List<HadithWordMeaning> words;
  final List<HadithTopicInfo> topics;

  /// Every installed book this hadith appears in.
  final List<HadithEntry> entries;

  /// The sources this record's fields came from, for attribution.
  final List<HadithSourceInfo> sources;

  /// Approved, published links to other content.
  final List<HadithRelationship> relationships;
}

/// A search request. [bookId] limits it to one book.
final class HadithQuery {
  const HadithQuery(
    this.text, {
    this.bookId,
    this.offset = 0,
    this.limit = 20,
    this.gradeTone,
    this.narratorOnly = false,
  });

  final String text;
  final String? bookId;
  final int offset;
  final int limit;

  /// Optional filter by grade tone name (`authentic`, `good`, `weak`, `neutral`).
  final String? gradeTone;
  final bool narratorOnly;
}

final class HadithSearchHit {
  const HadithSearchHit({
    required this.stableId,
    required this.title,
    required this.snippet,
    required this.score,
    this.bookIds = const [],
  });

  final String stableId;
  final LocalizedText title;

  /// The best matching text, unmodified, for highlighting by the UI.
  final LocalizedText snippet;
  final double score;
  final List<String> bookIds;
}

final class HadithSearchPage {
  const HadithSearchPage({
    required this.hits,
    required this.total,
    required this.offset,
  });

  static const empty = HadithSearchPage(hits: [], total: 0, offset: 0);

  final List<HadithSearchHit> hits;

  /// Matches found, capped at the repository's ranking window.
  final int total;
  final int offset;

  bool get hasMore => offset + hits.length < total;
}
