import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:math';

import 'package:crypto/crypto.dart' show sha256;
import 'package:just_audio/just_audio.dart';
import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'pilot_audio_recorder.dart';
import 'pilot_review.dart';

String pilotFormatDuration(Duration duration) {
  final seconds = max(0, duration.inSeconds);
  return '${(seconds ~/ 60).toString().padLeft(2, '0')}:${(seconds % 60).toString().padLeft(2, '0')}';
}

String pilotFormatBytes(int bytes) {
  if (bytes >= 1024 * 1024) {
    return '${(bytes / (1024 * 1024)).toStringAsFixed(1)} MB';
  }
  if (bytes >= 1024) return '${(bytes / 1024).toStringAsFixed(0)} KB';
  return '$bytes B';
}

/// One unsent recorder draft, persisted in private app storage until it is
/// successfully uploaded or explicitly cancelled/deleted by the tester.
class PilotPendingVoiceDraft {
  const PilotPendingVoiceDraft({
    required this.idempotencyKey,
    required this.path,
    required this.durationMs,
    required this.bytes,
    required this.lessonId,
    required this.lessonVersion,
    required this.lessonHash,
    required this.notes,
    required this.createdAt,
    this.pendingUpload = false,
  });

  final String idempotencyKey;
  final String path;
  final int durationMs;
  final int bytes;
  final String lessonId;
  final int lessonVersion;
  final String lessonHash;
  final String notes;
  final int createdAt;
  final bool pendingUpload;

  Duration get duration => Duration(milliseconds: durationMs);

  PilotPendingVoiceDraft copyWith({
    String? notes,
    bool? pendingUpload,
    int? durationMs,
    int? bytes,
  }) => PilotPendingVoiceDraft(
    idempotencyKey: idempotencyKey,
    path: path,
    durationMs: durationMs ?? this.durationMs,
    bytes: bytes ?? this.bytes,
    lessonId: lessonId,
    lessonVersion: lessonVersion,
    lessonHash: lessonHash,
    notes: notes ?? this.notes,
    createdAt: createdAt,
    pendingUpload: pendingUpload ?? this.pendingUpload,
  );

  Map<String, Object?> toJson() => {
    'idempotencyKey': idempotencyKey,
    'path': path,
    'durationMs': durationMs,
    'bytes': bytes,
    'lessonId': lessonId,
    'lessonVersion': lessonVersion,
    'lessonHash': lessonHash,
    'notes': notes,
    'createdAt': createdAt,
    'pendingUpload': pendingUpload,
  };

  static PilotPendingVoiceDraft? fromJson(Object? json) {
    if (json case {
      'idempotencyKey': final String idempotencyKey,
      'path': final String path,
      'durationMs': final int durationMs,
      'bytes': final int bytes,
      'lessonId': final String lessonId,
      'lessonVersion': final int lessonVersion,
      'lessonHash': final String lessonHash,
      'notes': final String notes,
      'createdAt': final int createdAt,
    }) {
      return PilotPendingVoiceDraft(
        idempotencyKey: idempotencyKey,
        path: path,
        durationMs: durationMs,
        bytes: bytes,
        lessonId: lessonId,
        lessonVersion: lessonVersion,
        lessonHash: lessonHash,
        notes: notes,
        createdAt: createdAt,
        pendingUpload: json['pendingUpload'] == true,
      );
    }
    return null;
  }
}

typedef PilotVoiceUpload = Future<(Map<String, Object?>?, String?)> Function({
  required String lessonId,
  required int version,
  required String hash,
  required String path,
  required String idempotencyKey,
  required String notes,
  required void Function(int sent, int total) onProgress,
});

/// Recorder, preview, optional written text, upload progress and safe retry
/// for one lesson's private voice note.
class PilotVoiceComposer extends StatefulWidget {
  const PilotVoiceComposer({
    required this.lessonId,
    required this.lessonVersion,
    required this.lessonHash,
    required this.ownerKey,
    required this.limits,
    required this.audioDirectory,
    required this.preferences,
    required this.onUpload,
    required this.onUploaded,
    this.recorder,
    super.key,
  });

  final String lessonId;
  final int lessonVersion;
  final String lessonHash;
  final String ownerKey;
  final PilotAudioLimits limits;
  final Directory audioDirectory;
  final SharedPreferencesWithCache preferences;
  final PilotVoiceUpload onUpload;
  final ValueChanged<Map<String, Object?>> onUploaded;
  final PilotAudioRecorder? recorder;

  @override
  State<PilotVoiceComposer> createState() => _PilotVoiceComposerState();
}

enum _VoicePhase { idle, recording, paused, draft, uploading }

class _PilotVoiceComposerState extends State<PilotVoiceComposer> {
  late final PilotAudioRecorder _recorder =
      widget.recorder ?? PilotAudioRecorder();
  late final TextEditingController _note = TextEditingController();
  late final String _draftKey =
      'pilot.audioDraft.${sha256.convert(utf8.encode(widget.ownerKey)).toString().substring(0, 12)}.${widget.lessonId}';

  _VoicePhase _phase = _VoicePhase.idle;
  PilotPendingVoiceDraft? _draft;
  Duration _elapsed = Duration.zero;
  double? _progress;
  String? _error;
  String? _info;
  String? _permissionState;
  Timer? _ticker;
  bool _polling = false;
  bool _disposed = false;

  bool get _active =>
      _phase == _VoicePhase.recording || _phase == _VoicePhase.paused;

  bool get _stale =>
      _draft != null &&
      (_draft!.lessonId != widget.lessonId ||
          _draft!.lessonVersion != widget.lessonVersion ||
          _draft!.lessonHash != widget.lessonHash);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!_disposed) unawaited(_restoreDraft());
    });
  }

  @override
  void dispose() {
    _disposed = true;
    _ticker?.cancel();
    _note.dispose();
    if (_active) {
      unawaited(_recorder.cancel().catchError((_) => PilotRecorderStatus.idle));
    }
    super.dispose();
  }

  Directory get _pendingDirectory =>
      Directory('${widget.audioDirectory.path}/pending');

  Future<void> _restoreDraft() async {
    final raw = widget.preferences.getString(_draftKey);
    if (raw == null) return;
    try {
      final draft = PilotPendingVoiceDraft.fromJson(jsonDecode(raw));
      if (draft == null) {
        await widget.preferences.remove(_draftKey);
        return;
      }
      if (!File(draft.path).existsSync()) {
        await widget.preferences.remove(_draftKey);
        return;
      }
      if (!mounted) return;
      setState(() {
        _draft = draft;
        _phase = _VoicePhase.draft;
        _elapsed = draft.duration;
        if (_note.text.isEmpty && draft.notes.isNotEmpty) {
          _note.text = draft.notes;
        }
        _info = draft.pendingUpload
            ? _l(
                'التسجيل محفوظ على جهازك بانتظار الإرسال. اضغط إعادة المحاولة.',
                'Saved on your device and waiting to upload. Tap Retry upload.',
              )
            : _l(
                'يوجد تسجيل غير مُرسل محفوظ على جهازك. يمكنك المعاينة أو الإرسال أو الحذف.',
                'An unsent recording is kept on your device. Preview, send or delete it.',
              );
      });
    } on Object {
      await widget.preferences.remove(_draftKey);
    }
  }

  Future<void> _persistDraft(PilotPendingVoiceDraft? draft) async {
    if (draft == null) {
      await widget.preferences.remove(_draftKey);
    } else {
      await widget.preferences.setString(_draftKey, jsonEncode(draft.toJson()));
    }
  }

  String _newIdempotencyKey() {
    final random = Random.secure();
    String hex() => random.nextInt(1 << 32).toRadixString(16).padLeft(8, '0');
    return 'vn_${DateTime.now().millisecondsSinceEpoch}_${hex()}${hex()}${hex()}';
  }

  Future<void> _startRecording() async {
    setState(() {
      _error = null;
      _info = null;
      _progress = null;
    });
    if (_phase == _VoicePhase.draft) return;
    var permission = await _recorder.permissionStatus();
    if (!mounted) return;
    if (permission == 'denied') {
      permission = await _recorder.requestPermission();
      if (!mounted) return;
    }
    _permissionState = permission;
    if (permission != 'granted') {
      setState(() {
        _error = switch (permission) {
          'unavailable' => _l(
            'الميكروفون غير متاح على هذا الجهاز.',
            'Microphone is unavailable on this device.',
          ),
          'permanently_denied' => _l(
            'إذن الميكروفون مرفوض نهائيًا. افتح الإعدادات واسمح بالميكروفون.',
            'Microphone permission is permanently denied. Open Settings to allow it.',
          ),
          _ => _l(
            'تم رفض إذن الميكروفون. اضغط مرة أخرى للسماح.',
            'Microphone permission was denied. Tap again to allow.',
          ),
        };
      });
      return;
    }
    try {
      final dir = _pendingDirectory;
      if (!dir.existsSync()) dir.createSync(recursive: true);
      final key = _newIdempotencyKey();
      final path = '${dir.path}/$key.m4a';
      final status = await _recorder.start(
        path: path,
        maxDuration: widget.limits.maxDuration,
        maxBytes: widget.limits.maxBytes,
      );
      if (!mounted) return;
      setState(() {
        _phase = _VoicePhase.recording;
        _elapsed = status.elapsed;
        _draft = null;
        _progress = null;
        _error = null;
        _info = null;
      });
      _startTicker();
    } on PilotAudioRecorderException catch (error) {
      if (!mounted) return;
      setState(() => _error = _recorderErrorText(error.code));
    } on Object {
      if (!mounted) return;
      setState(
        () => _error = _l('تعذّر بدء التسجيل.', 'Could not start recording.'),
      );
    }
  }

  String _l(String ar, String en) {
    final isArabic =
        mounted && Localizations.maybeLocaleOf(context)?.languageCode == 'ar';
    return isArabic ? ar : en;
  }

  String _recorderErrorText(String code) => switch (code) {
    'microphone_unavailable' => _l(
      'الميكروفون غير متاح على هذا الجهاز.',
      'Microphone is unavailable on this device.',
    ),
    'permission_denied' => _l(
      'إذن الميكروفون مطلوب للتسجيل.',
      'Microphone permission is required to record.',
    ),
    'record_failed' => _l('تعذّر بدء التسجيل.', 'Could not start recording.'),
    'busy' => _l('يوجد تسجيل آخر قيد التشغيل.', 'Another recording is active.'),
    'too_short' => _l('التسجيل قصير جدًا.', 'Recording is too short.'),
    _ => _l('حدث خطأ في التسجيل.', 'Recording error.'),
  };

  void _startTicker() {
    _ticker?.cancel();
    _ticker = Timer.periodic(const Duration(milliseconds: 250), (_) {
      unawaited(_pollRecorder());
    });
  }

  Future<void> _pollRecorder() async {
    if (_disposed || _polling || !_active) return;
    _polling = true;
    try {
      final status = await _recorder.status();
      if (_disposed || status == null || !_active) return;
      if (status.isStopped || status.hasError) {
        await _finishFromNative(status);
        return;
      }
      if (mounted) setState(() => _elapsed = status.elapsed);
    } finally {
      _polling = false;
    }
  }

  Future<void> _finishFromNative(PilotRecorderStatus status) async {
    _ticker?.cancel();
    if (status.hasError || status.path == null) {
      if (status.path != null) {
        try {
          File(status.path!).deleteSync();
        } on Object {
          // The file may already be gone; there is nothing else to clean up.
        }
      }
      if (!mounted) return;
      setState(() {
        _phase = _VoicePhase.idle;
        _draft = null;
        _error = _recorderErrorText(status.reason ?? 'record_failed');
      });
      return;
    }
    final file = File(status.path!);
    if (!file.existsSync()) {
      if (!mounted) return;
      setState(() {
        _phase = _VoicePhase.idle;
        _error = _l(
          'تعذّر العثور على ملف التسجيل.',
          'Recording file is missing.',
        );
      });
      return;
    }
    final bytes = file.lengthSync();
    final key = file.uri.pathSegments.last.replaceAll('.m4a', '');
    final draft = PilotPendingVoiceDraft(
      idempotencyKey: key,
      path: file.path,
      durationMs: status.elapsed.inMilliseconds,
      bytes: bytes,
      lessonId: widget.lessonId,
      lessonVersion: widget.lessonVersion,
      lessonHash: widget.lessonHash,
      notes: _note.text.trim(),
      createdAt: DateTime.now().millisecondsSinceEpoch,
    );
    await _persistDraft(draft);
    if (!mounted) return;
    setState(() {
      _draft = draft;
      _phase = _VoicePhase.draft;
      _elapsed = draft.duration;
      _error = null;
      _info = switch (status.reason) {
        'limit_duration' => _l(
          'توقف التسجيل عند الحد الأقصى للمدة.',
          'Recording stopped at the maximum duration.',
        ),
        'limit_size' => _l(
          'توقف التسجيل عند الحد الأقصى لحجم الملف.',
          'Recording stopped at the maximum file size.',
        ),
        'interrupted' => _l(
          'توقف التسجيل لأن التطبيق غادر المقدمة أو جاءت مكالمة. يمكنك المعاينة أو إعادة التسجيل.',
          'Recording stopped because the app left the foreground or a call arrived.',
        ),
        _ => _l(
          'التسجيل جاهز للمعاينة والإرسال.',
          'Recording is ready to preview and submit.',
        ),
      };
    });
  }

  Future<void> _pauseRecording() async {
    try {
      final status = await _recorder.pause();
      if (!mounted) return;
      setState(() {
        _phase = _VoicePhase.paused;
        _elapsed = status.elapsed;
      });
    } on PilotAudioRecorderException catch (error) {
      if (!mounted) return;
      setState(() => _error = _recorderErrorText(error.code));
    }
  }

  Future<void> _resumeRecording() async {
    try {
      final status = await _recorder.resume();
      if (!mounted) return;
      setState(() {
        _phase = _VoicePhase.recording;
        _elapsed = status.elapsed;
      });
    } on PilotAudioRecorderException catch (error) {
      if (!mounted) return;
      setState(() => _error = _recorderErrorText(error.code));
    }
  }

  Future<void> _stopRecording() async {
    try {
      final status = await _recorder.stop();
      await _finishFromNative(status);
    } on PilotAudioRecorderException catch (error) {
      _ticker?.cancel();
      if (!mounted) return;
      setState(() {
        _phase = _VoicePhase.idle;
        _error = _recorderErrorText(error.code);
      });
    }
  }

  Future<void> _cancelRecording() async {
    _ticker?.cancel();
    try {
      await _recorder.cancel();
    } on Object {
      // Native recorder may already be idle.
    }
    if (!mounted) return;
    setState(() {
      _phase = _VoicePhase.idle;
      _elapsed = Duration.zero;
      _draft = null;
      _error = null;
      _info = null;
    });
  }

  Future<void> _deleteDraft() async {
    final draft = _draft;
    if (_phase == _VoicePhase.uploading) return;
    if (draft != null) {
      try {
        final file = File(draft.path);
        if (file.existsSync()) file.deleteSync();
      } on Object {
        // Deletion is best effort; the preference is still cleared.
      }
      await _persistDraft(null);
    }
    if (!mounted) return;
    setState(() {
      _phase = _VoicePhase.idle;
      _draft = null;
      _elapsed = Duration.zero;
      _progress = null;
      _error = null;
      _info = null;
    });
  }

  Future<void> _reRecord() async {
    await _deleteDraft();
    if (!mounted) return;
    await _startRecording();
  }

  Future<void> _submit() async {
    final draft = _draft;
    if (draft == null || _phase == _VoicePhase.uploading) return;
    if (_stale) {
      setState(() {
        _error = _l(
          'الدرس تغيّر بعد التسجيل، لذلك لن يُرسل هذا التسجيل للنسخة الجديدة. احذفه أو أعد التسجيل.',
          'The lesson changed after recording; this recording will not be attached to a newer version. Delete or re-record it.',
        );
      });
      return;
    }
    final notes = _note.text.trim();
    final updatedDraft = draft.copyWith(notes: notes);
    await _persistDraft(updatedDraft);
    if (!mounted) return;
    setState(() {
      _draft = updatedDraft;
      _phase = _VoicePhase.uploading;
      _progress = 0;
      _error = null;
      _info = _l('جارٍ رفع التسجيل…', 'Uploading recording…');
    });
    final (json, error) = await widget.onUpload(
      lessonId: updatedDraft.lessonId,
      version: updatedDraft.lessonVersion,
      hash: updatedDraft.lessonHash,
      path: updatedDraft.path,
      idempotencyKey: updatedDraft.idempotencyKey,
      notes: notes,
      onProgress: (sent, total) {
        if (!mounted || total <= 0) return;
        setState(() => _progress = (sent / total).clamp(0.0, 1.0));
      },
    );
    if (!mounted) return;
    if (json != null) {
      try {
        final file = File(updatedDraft.path);
        if (file.existsSync()) file.deleteSync();
      } on Object {
        // The server already has the verified copy; local cleanup is best effort.
      }
      await _persistDraft(null);
      if (!mounted) return;
      setState(() {
        _phase = _VoicePhase.idle;
        _draft = null;
        _elapsed = Duration.zero;
        _progress = null;
        _error = null;
        _info = _l('تم إرسال الملاحظة الصوتية.', 'Voice note sent.');
        _note.clear();
      });
      widget.onUploaded(json);
      return;
    }
    final pending = error == 'offline';
    final failed = updatedDraft.copyWith(pendingUpload: pending);
    await _persistDraft(failed);
    if (!mounted) return;
    setState(() {
      _draft = failed;
      _phase = _VoicePhase.draft;
      _progress = null;
      _info = null;
      _error = switch (error) {
        'offline' => _l(
          'لا يوجد اتصال. التسجيل محفوظ على جهازك وسيُرسل عند إعادة المحاولة.',
          'Offline. The recording is kept on this device until you retry.',
        ),
        'lesson_changed' => _l(
          'تغيّر الدرس قبل الإرسال، لذلك لم يُرسل التسجيل. احذفه أو أعد التسجيل.',
          'The lesson changed before upload; the recording was not attached.',
        ),
        'unauthorized' => _l(
          'المفتاح غير صالح أو أُلغي.',
          'The review key is not valid or was revoked.',
        ),
        'too_large' => _l(
          'حجم الملف أكبر من الحد المسموح.',
          'The recording file is too large.',
        ),
        'duration_too_long' => _l(
          'مدة التسجيل أطول من الحد المسموح.',
          'The recording is too long.',
        ),
        'quota_exceeded' => _l(
          'مساحة التخزين الصوتي ممتلئة.',
          'Audio storage quota is full.',
        ),
        'idempotency_conflict' => _l(
          'تم استخدام معرّف إرسال هذا التسجيل سابقًا. احذف التسجيل وسجّل من جديد.',
          'This draft was already submitted with different content.',
        ),
        _ => _l(
          'تعذّر إرسال التسجيل. التسجيل محفوظ على جهازك؛ يمكنك إعادة المحاولة.',
          'Upload failed. The recording is kept on your device for retry.',
        ),
      };
    });
  }

  @override
  Widget build(BuildContext context) {
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    final theme = Theme.of(context);
    final draft = _draft;
    final recording = _active;
    return Card(
      margin: const EdgeInsets.only(top: 12),
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Icon(
                  Icons.mic,
                  semanticLabel: ar ? 'ملاحظة صوتية' : 'Voice note',
                ),
                const SizedBox(width: 8),
                Expanded(
                  child: Text(
                    ar ? 'تسجيل ملاحظة صوتية' : 'Record a voice note',
                    style: theme.textTheme.titleMedium,
                  ),
                ),
              ],
            ),
            const SizedBox(height: 8),
            TextField(
              controller: _note,
              enabled: _phase != _VoicePhase.uploading,
              maxLines: 3,
              maxLength: widget.limits.maxNoteLength,
              decoration: InputDecoration(
                labelText: ar
                    ? 'ملاحظة مكتوبة (اختيارية مع التسجيل)'
                    : 'Written note (optional with the recording)',
              ),
            ),
            const SizedBox(height: 4),
            if (recording)
              Wrap(
                spacing: 8,
                runSpacing: 8,
                crossAxisAlignment: WrapCrossAlignment.center,
                children: [
                  Semantics(
                    liveRegion: true,
                    label: ar
                        ? 'مدة التسجيل ${pilotFormatDuration(_elapsed)}'
                        : 'Recording time ${pilotFormatDuration(_elapsed)}',
                    child: Row(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Icon(
                          _phase == _VoicePhase.paused
                              ? Icons.pause_circle
                              : Icons.fiber_manual_record,
                          color: _phase == _VoicePhase.paused
                              ? theme.colorScheme.outline
                              : theme.colorScheme.error,
                        ),
                        const SizedBox(width: 6),
                        Text(
                          '${pilotFormatDuration(_elapsed)} / ${pilotFormatDuration(widget.limits.maxDuration)}',
                          style: theme.textTheme.titleMedium,
                        ),
                      ],
                    ),
                  ),
                  if (_phase == _VoicePhase.recording)
                    OutlinedButton.icon(
                      onPressed: _pauseRecording,
                      icon: const Icon(Icons.pause),
                      label: Text(ar ? 'إيقاف مؤقت' : 'Pause'),
                    )
                  else
                    FilledButton.icon(
                      onPressed: _resumeRecording,
                      icon: const Icon(Icons.play_arrow),
                      label: Text(ar ? 'استئناف' : 'Resume'),
                    ),
                  FilledButton.icon(
                    onPressed: _stopRecording,
                    icon: const Icon(Icons.stop),
                    label: Text(ar ? 'إيقاف' : 'Stop'),
                  ),
                  TextButton.icon(
                    onPressed: _cancelRecording,
                    icon: const Icon(Icons.close),
                    label: Text(ar ? 'إلغاء' : 'Cancel'),
                  ),
                ],
              ),
            if (_phase == _VoicePhase.idle) ...[
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  FilledButton.icon(
                    onPressed: _startRecording,
                    icon: const Icon(Icons.mic),
                    label: Text(
                      ar ? 'تسجيل ملاحظة صوتية' : 'Record voice note',
                    ),
                  ),
                ],
              ),
              const SizedBox(height: 4),
              Text(
                ar
                    ? 'الحد الأقصى ${pilotFormatDuration(widget.limits.maxDuration)} و${pilotFormatBytes(widget.limits.maxBytes)}. يُطلب إذن الميكروفون فقط عند التسجيل، ولا يتم التسجيل في الخلفية.'
                    : 'Limit ${pilotFormatDuration(widget.limits.maxDuration)} and ${pilotFormatBytes(widget.limits.maxBytes)}. Microphone permission is requested only when you record, and recording never runs in the background.',
                style: theme.textTheme.bodySmall,
              ),
            ],
            if (draft != null && _phase != _VoicePhase.uploading) ...[
              const SizedBox(height: 8),
              if (_stale)
                Container(
                  padding: const EdgeInsets.all(8),
                  color: theme.colorScheme.errorContainer,
                  child: Text(
                    ar
                        ? 'تحذير: نسخة الدرس الحالية مختلفة عن النسخة التي سُجّل عليها هذا التسجيل. لن يُرسل إلا بعد إعادة التسجيل.'
                        : 'Warning: the current lesson version differs from the version recorded. This draft cannot be submitted unless recorded again.',
                    style: TextStyle(color: theme.colorScheme.onErrorContainer),
                  ),
                ),
              const SizedBox(height: 8),
              if (_draft!.pendingUpload) ...[
                Text(
                  ar
                      ? 'بانتظار الإرسال — محفوظ على جهازك'
                      : 'Pending upload — kept on this device',
                  style: theme.textTheme.labelLarge?.copyWith(
                    color: theme.colorScheme.error,
                  ),
                ),
                const SizedBox(height: 4),
              ],
              Text(
                '${pilotFormatDuration(draft.duration)} · ${pilotFormatBytes(draft.bytes)} · M4A/AAC',
                style: theme.textTheme.bodySmall,
              ),
              const SizedBox(height: 8),
              _LocalAudioPreview(path: draft.path),
              const SizedBox(height: 8),
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  FilledButton.icon(
                    onPressed: _stale ? null : _submit,
                    icon: const Icon(Icons.send),
                    label: Text(
                      ar ? 'إرسال الملاحظة الصوتية' : 'Send voice note',
                    ),
                  ),
                  OutlinedButton.icon(
                    onPressed: _reRecord,
                    icon: const Icon(Icons.refresh),
                    label: Text(ar ? 'إعادة التسجيل' : 'Re-record'),
                  ),
                  TextButton.icon(
                    onPressed: _deleteDraft,
                    icon: const Icon(Icons.delete_outline),
                    label: Text(ar ? 'حذف' : 'Delete'),
                  ),
                ],
              ),
              if (draft.pendingUpload && !_stale)
                TextButton.icon(
                  onPressed: _submit,
                  icon: const Icon(Icons.cloud_upload_outlined),
                  label: Text(ar ? 'إعادة محاولة الإرسال' : 'Retry upload'),
                ),
            ],
            if (_phase == _VoicePhase.uploading) ...[
              const SizedBox(height: 12),
              LinearProgressIndicator(
                value: _progress,
                semanticsLabel: ar ? 'تقدم رفع التسجيل' : 'Upload progress',
              ),
              const SizedBox(height: 6),
              Text(
                '${((_progress ?? 0) * 100).round()}% — ${ar ? 'جارٍ رفع التسجيل…' : 'Uploading recording…'}',
              ),
            ],
            if (_info != null && _phase != _VoicePhase.uploading) ...[
              const SizedBox(height: 8),
              Semantics(
                liveRegion: true,
                child: Text(_info!, style: theme.textTheme.bodySmall),
              ),
            ],
            if (_error != null) ...[
              const SizedBox(height: 8),
              Semantics(
                liveRegion: true,
                child: Text(
                  _error!,
                  style: TextStyle(color: theme.colorScheme.error),
                ),
              ),
              if (_permissionState == 'permanently_denied')
                TextButton.icon(
                  onPressed: () => _recorder.openSettings(),
                  icon: const Icon(Icons.settings),
                  label: Text(ar ? 'فتح الإعدادات' : 'Open Settings'),
                ),
            ],
          ],
        ),
      ),
    );
  }
}

/// Preview player for an unsent local recording; it is created only on play.
class _LocalAudioPreview extends StatefulWidget {
  const _LocalAudioPreview({required this.path});

  final String path;

  @override
  State<_LocalAudioPreview> createState() => _LocalAudioPreviewState();
}

class _LocalAudioPreviewState extends State<_LocalAudioPreview> {
  AudioPlayer? _player;
  bool _loading = false;
  String? _error;

  @override
  void dispose() {
    unawaited(_player?.dispose());
    super.dispose();
  }

  Future<void> _toggle() async {
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    if (_loading) return;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      var player = _player;
      if (player == null) {
        player = AudioPlayer();
        _player = player;
        await player.setFilePath(widget.path);
      }
      if (player.playing) {
        await player.pause();
      } else {
        if (player.processingState == ProcessingState.completed) {
          await player.seek(Duration.zero);
        }
        await player.play();
      }
    } on Object {
      if (mounted) {
        setState(() {
          _error = ar
              ? 'تعذّرت معاينة التسجيل.'
              : 'Could not preview the recording.';
        });
      }
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    final player = _player;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Row(
          children: [
            if (player == null)
              OutlinedButton.icon(
                onPressed: _loading ? null : _toggle,
                icon: const Icon(Icons.play_arrow),
                label: Text(ar ? 'معاينة التسجيل' : 'Preview recording'),
              )
            else
              StreamBuilder<PlayerState>(
                stream: player.playerStateStream,
                builder: (context, snapshot) {
                  final playing = snapshot.data?.playing ?? false;
                  final completed =
                      snapshot.data?.processingState ==
                      ProcessingState.completed;
                  return OutlinedButton.icon(
                    onPressed: _loading ? null : _toggle,
                    icon: Icon(playing ? Icons.pause : Icons.play_arrow),
                    label: Text(
                      playing
                          ? (ar ? 'إيقاف المؤقت' : 'Pause')
                          : completed
                          ? (ar ? 'إعادة المعاينة' : 'Replay')
                          : (ar ? 'معاينة التسجيل' : 'Preview recording'),
                    ),
                  );
                },
              ),
            const SizedBox(width: 8),
            if (player != null)
              Expanded(
                child: StreamBuilder<Duration>(
                  stream: player.positionStream,
                  builder: (context, snapshot) {
                    final position = snapshot.data ?? Duration.zero;
                    final total = player.duration ?? Duration.zero;
                    final value = total.inMilliseconds > 0
                        ? (position.inMilliseconds / total.inMilliseconds)
                              .clamp(0.0, 1.0)
                        : 0.0;
                    return Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        LinearProgressIndicator(value: value),
                        const SizedBox(height: 2),
                        Text(
                          '${pilotFormatDuration(position)} / ${pilotFormatDuration(total)}',
                          style: Theme.of(context).textTheme.bodySmall,
                        ),
                      ],
                    );
                  },
                ),
              ),
          ],
        ),
        if (_error != null)
          Text(
            _error!,
            style: TextStyle(color: Theme.of(context).colorScheme.error),
          ),
      ],
    );
  }
}

/// Plays one of the signed-in tester's own submitted voice notes via an
/// authenticated endpoint (X-Pilot-Key header), created lazily on play.
class PilotServerAudioPlayer extends StatefulWidget {
  const PilotServerAudioPlayer({
    required this.audio,
    required this.ownerKey,
    super.key,
  });

  final PilotAudioMeta audio;
  final String ownerKey;

  @override
  State<PilotServerAudioPlayer> createState() => _PilotServerAudioPlayerState();
}

class _PilotServerAudioPlayerState extends State<PilotServerAudioPlayer> {
  AudioPlayer? _player;
  bool _loading = false;
  String? _error;

  @override
  void dispose() {
    unawaited(_player?.dispose());
    super.dispose();
  }

  Future<void> _toggle() async {
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    if (_loading) return;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      var player = _player;
      if (player == null) {
        player = AudioPlayer();
        _player = player;
        await player.setAudioSource(
          AudioSource.uri(
            pilotAudioPlayUri(widget.audio.id),
            headers: {'X-Pilot-Key': widget.ownerKey},
          ),
        );
      }
      if (player.playing) {
        await player.pause();
      } else {
        if (player.processingState == ProcessingState.completed) {
          await player.seek(Duration.zero);
        }
        await player.play();
      }
    } on Object {
      if (mounted) {
        setState(() {
          _error = ar
              ? 'تعذّر تشغيل التسجيل.'
              : 'Could not play the recording.';
        });
      }
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    final theme = Theme.of(context);
    final player = _player;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Wrap(
          spacing: 8,
          runSpacing: 4,
          crossAxisAlignment: WrapCrossAlignment.center,
          children: [
            if (player == null)
              OutlinedButton.icon(
                key: ValueKey('play-audio-${widget.audio.id}'),
                onPressed: _loading ? null : _toggle,
                icon: const Icon(Icons.play_arrow),
                label: Text(ar ? 'تشغيل التسجيل' : 'Play recording'),
              )
            else
              StreamBuilder<PlayerState>(
                stream: player.playerStateStream,
                builder: (context, snapshot) {
                  final playing = snapshot.data?.playing ?? false;
                  final completed =
                      snapshot.data?.processingState ==
                      ProcessingState.completed;
                  return OutlinedButton.icon(
                    key: ValueKey('play-audio-${widget.audio.id}'),
                    onPressed: _loading ? null : _toggle,
                    icon: Icon(playing ? Icons.pause : Icons.play_arrow),
                    label: Text(
                      playing
                          ? (ar ? 'إيقاف مؤقت' : 'Pause')
                          : completed
                          ? (ar ? 'إعادة التشغيل' : 'Replay')
                          : (ar ? 'تشغيل التسجيل' : 'Play recording'),
                    ),
                  );
                },
              ),
            Text(
              '${pilotFormatDuration(widget.audio.duration)} · ${pilotFormatBytes(widget.audio.bytes)}',
              style: theme.textTheme.bodySmall,
            ),
          ],
        ),
        if (player != null)
          StreamBuilder<Duration>(
            stream: player.positionStream,
            builder: (context, snapshot) {
              final position = snapshot.data ?? Duration.zero;
              final total = player.duration ?? widget.audio.duration;
              final value = total.inMilliseconds > 0
                  ? (position.inMilliseconds / total.inMilliseconds).clamp(
                      0.0,
                      1.0,
                    )
                  : 0.0;
              return Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  const SizedBox(height: 6),
                  LinearProgressIndicator(value: value),
                  const SizedBox(height: 2),
                  Text(
                    '${pilotFormatDuration(position)} / ${pilotFormatDuration(total)}',
                    style: theme.textTheme.bodySmall,
                  ),
                ],
              );
            },
          ),
        if (_error != null)
          Text(_error!, style: TextStyle(color: theme.colorScheme.error)),
      ],
    );
  }
}
