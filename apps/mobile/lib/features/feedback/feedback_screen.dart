import 'dart:async';
import 'dart:convert';
import 'dart:typed_data';

import 'package:flutter/foundation.dart' as foundation;
import 'package:flutter/services.dart'
    show Clipboard, ClipboardData, MethodChannel;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../core/content/managed_library.dart';
import '../../core/diagnostics/error_log.dart';
import '../../core/localization/l10n_extension.dart';
import '../../core/theme/app_tokens.dart';
import '../../core/widgets/fit_longest_word.dart';
import '../../core/widgets/madar_loader.dart';
import '../../core/widgets/responsive_content.dart';

const _maxFeedbackImageBytes = 2 * 1024 * 1024;
const _feedbackImages = MethodChannel('madar/feedback-image');

enum FeedbackKind { problem, suggestion }

enum FeedbackResult { sent, tooMany, failed }

/// The follow-up number and secret code of a message, when the server gives
/// them. They are shown once and kept nowhere: not here and, for the code, not
/// on the server.
typedef FeedbackTicket = ({String ref, String code});

/// Where a sender follows a message, without an account. The number goes after
/// the #, which is not sent to the server; the code is typed there.
Uri feedbackFollowPage(String ref, {required bool arabic}) => Uri(
  scheme: 'https',
  host: 'quran.abdulrahmanalsaeed.com',
  path: '/admin/',
  queryParameters: {'support': '1', if (!arabic) 'lang': 'en'},
  fragment: ref,
);

/// Sends a report or suggestion to the dashboard, which keeps it and
/// emails it to the owner. Only user-entered information, an explicitly
/// selected image, and the build number are sent.
class FeedbackApi {
  FeedbackApi(this._client);

  final http.Client _client;

  static final endpoint = Uri.https('quran.abdulrahmanalsaeed.com', '/admin/', {
    'report': '1',
  });

  Future<FeedbackResult> send({
    required FeedbackKind kind,
    required String message,
    String contact = '',
    Uint8List? image,
    void Function(FeedbackTicket ticket)? onTicket,
  }) async {
    final tooLarge = image != null && image.length > _maxFeedbackImageBytes;
    if (tooLarge || image?.isEmpty == true) {
      return FeedbackResult.failed;
    }
    try {
      final response = await _client
          .post(
            endpoint,
            headers: const {'Content-Type': 'application/json'},
            body: jsonEncode({
              'kind': kind.name,
              'message': message.trim(),
              'contact': contact.trim(),
              'app': 'build ${ManagedFeedVersion.build}',
              if (image != null) 'image': base64Encode(image),
            }),
          )
          .timeout(const Duration(seconds: 20));
      if (image != null &&
          (response.statusCode == 200 || response.statusCode == 201)) {
        final receipt = jsonDecode(response.body);
        if (receipt is! Map || receipt['image'] != true) {
          return FeedbackResult.failed;
        }
      }
      if (response.statusCode == 201) {
        final ticket = _ticket(response.body);
        if (ticket != null) onTicket?.call(ticket);
      }
      return switch (response.statusCode) {
        201 || 200 => FeedbackResult.sent,
        429 => FeedbackResult.tooMany,
        _ => FeedbackResult.failed,
      };
    } on Object {
      return FeedbackResult.failed;
    }
  }

  /// An older server answers without them; the message has still arrived.
  static FeedbackTicket? _ticket(String body) {
    try {
      final receipt = jsonDecode(body);
      if (receipt case {'ref': final String ref, 'code': final String code}
          when RegExp(r'^[A-Z0-9-]{6,20}$').hasMatch(ref) &&
              RegExp(r'^[A-Z0-9]{8,30}$').hasMatch(code)) {
        return (ref: ref, code: code);
      }
    } on FormatException {
      return null;
    }
    return null;
  }
}

final feedbackApiProvider = Provider<FeedbackApi>((ref) {
  final client = http.Client();
  ref.onDispose(client.close);
  return FeedbackApi(client);
});

class FeedbackScreen extends ConsumerStatefulWidget {
  const FeedbackScreen({super.key, this.initialMessage = ''});

  /// Starts the message, e.g. with the hadith it is about.
  final String initialMessage;

  @override
  ConsumerState<FeedbackScreen> createState() => _FeedbackScreenState();
}

class _FeedbackScreenState extends ConsumerState<FeedbackScreen> {
  final _message = TextEditingController();
  final _contact = TextEditingController();
  FeedbackKind _kind = FeedbackKind.problem;
  FeedbackTicket? _ticket;
  bool _sending = false;
  bool _sent = false;
  bool _picking = false;
  Uint8List? _image;

  @override
  void initState() {
    super.initState();
    _message.text = widget.initialMessage;
  }

  bool get _canPick {
    const android = foundation.TargetPlatform.android;
    return !foundation.kIsWeb && foundation.defaultTargetPlatform == android;
  }

  bool get _ar => Localizations.localeOf(context).languageCode == 'ar';

  Future<void> _pickImage() async {
    setState(() => _picking = true);
    try {
      final image = await _feedbackImages.invokeMethod<Uint8List>('pick');
      if (mounted && image != null) setState(() => _image = image);
    } on Object {
      if (mounted) {
        final message = _ar
            ? 'اختر صورة PNG أو JPEG أصغر.'
            : 'Choose a smaller PNG or JPEG image.';
        final snack = SnackBar(content: Text(message));
        ScaffoldMessenger.of(context).showSnackBar(snack);
      }
    } finally {
      if (mounted) setState(() => _picking = false);
    }
  }

  @override
  void dispose() {
    _message.dispose();
    _contact.dispose();
    super.dispose();
  }

  Future<void> _send() async {
    final l10n = context.l10n;
    if (_message.text.trim().length < 5) {
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(l10n.feedbackTooShort)));
      return;
    }
    setState(() => _sending = true);
    final result = await ref
        .read(feedbackApiProvider)
        .send(
          kind: _kind,
          message: _message.text,
          contact: _contact.text,
          image: _image,
          onTicket: (ticket) => _ticket = ticket,
        );
    if (!mounted) return;
    setState(() {
      _sending = false;
      _sent = result == FeedbackResult.sent;
      if (_sent) _image = null;
    });
    if (result != FeedbackResult.sent) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(
            result == FeedbackResult.tooMany
                ? l10n.feedbackTooMany
                : l10n.feedbackFailed,
          ),
        ),
      );
    }
  }

  Widget _imageControls() {
    final ar = _ar;
    final busy = _sending || _picking;
    final image = _image;
    final attach = ar ? 'إرفاق صورة (اختياري)' : 'Attach image (optional)';
    final remove = ar ? 'إزالة الصورة' : 'Remove image';
    final help = ar
        ? 'اختر لقطة شاشة بدون معلومات شخصية (PNG أو JPEG). تُرسل مع البلاغ إلى الإدارة فقط.'
        : 'Choose a screenshot without personal information (PNG or JPEG). It is sent only to the administrators.';
    final style = Theme.of(context).textTheme.bodySmall;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        OutlinedButton.icon(
          key: const Key('feedback-image'),
          onPressed: busy ? null : _pickImage,
          icon: const Icon(Icons.add_photo_alternate_outlined),
          label: Text(attach),
        ),
        Text(help, style: style),
        if (image != null) ...[
          Image.memory(
            image,
            height: 120,
            cacheWidth: 480,
            fit: BoxFit.contain,
            errorBuilder: (_, _, _) => const Icon(Icons.broken_image),
          ),
          TextButton.icon(
            onPressed: busy ? null : () => setState(() => _image = null),
            icon: const Icon(Icons.close),
            label: Text(remove),
          ),
        ],
        const SizedBox(height: AppSpacing.md),
      ],
    );
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    return Scaffold(
      appBar: AppBar(title: Text(l10n.feedbackTitle)),
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsets.all(AppSpacing.gutter),
          children: [
            ResponsiveContent(
              child: _sent
                  ? Column(
                      key: const Key('feedback-sent'),
                      children: [
                        const SizedBox(height: AppSpacing.xxl),
                        Icon(
                          Icons.check_circle_outline,
                          size: 72,
                          color: theme.colorScheme.primary,
                        ),
                        const SizedBox(height: AppSpacing.lg),
                        Text(
                          l10n.feedbackThanks,
                          textAlign: TextAlign.center,
                          style: theme.textTheme.titleLarge,
                        ),
                        const SizedBox(height: AppSpacing.lg),
                        if (_ticket case final ticket?)
                          _TicketCard(ticket: ticket, arabic: _ar),
                        FilledButton(
                          onPressed: () => Navigator.of(context).maybePop(),
                          child: Text(l10n.feedbackDone),
                        ),
                      ],
                    )
                  : Column(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        Text(
                          l10n.feedbackIntro,
                          style: theme.textTheme.bodyLarge,
                        ),
                        const SizedBox(height: AppSpacing.lg),
                        SegmentedButton<FeedbackKind>(
                          key: const Key('feedback-kind'),
                          segments: [
                            ButtonSegment(
                              value: FeedbackKind.problem,
                              icon: const Icon(Icons.report_problem_outlined),
                              label: FitLongestWord(
                                child: Text(l10n.feedbackProblem),
                              ),
                            ),
                            ButtonSegment(
                              value: FeedbackKind.suggestion,
                              icon: const Icon(Icons.lightbulb_outline),
                              label: FitLongestWord(
                                child: Text(l10n.feedbackSuggestion),
                              ),
                            ),
                          ],
                          selected: {_kind},
                          onSelectionChanged: (value) =>
                              setState(() => _kind = value.single),
                        ),
                        const SizedBox(height: AppSpacing.lg),
                        TextField(
                          key: const Key('feedback-message'),
                          controller: _message,
                          minLines: 6,
                          maxLines: 12,
                          maxLength: 3000,
                          textInputAction: TextInputAction.newline,
                          decoration: InputDecoration(
                            labelText: _kind == FeedbackKind.problem
                                ? l10n.feedbackProblemHint
                                : l10n.feedbackSuggestionHint,
                            alignLabelWithHint: true,
                            border: const OutlineInputBorder(),
                          ),
                        ),
                        const SizedBox(height: AppSpacing.md),
                        TextField(
                          key: const Key('feedback-contact'),
                          controller: _contact,
                          maxLength: 200,
                          keyboardType: TextInputType.emailAddress,
                          decoration: InputDecoration(
                            labelText: l10n.feedbackContact,
                            border: const OutlineInputBorder(),
                          ),
                        ),
                        Text(
                          l10n.feedbackPrivacy,
                          style: theme.textTheme.bodySmall,
                        ),
                        const SizedBox(height: AppSpacing.lg),
                        if (_canPick) _imageControls(),
                        FilledButton.icon(
                          key: const Key('feedback-send'),
                          onPressed: _sending || _picking ? null : _send,
                          icon: _sending
                              ? const SizedBox.square(
                                  dimension: 18,
                                  child: MadarLoader(),
                                )
                              : const Icon(Icons.send_outlined),
                          label: Text(l10n.feedbackSend),
                        ),
                        const SizedBox(height: AppSpacing.lg),
                        const Divider(),
                        // What the phone itself kept about failures.
                        const ErrorReportTile(),
                      ],
                    ),
            ),
          ],
        ),
      ),
    );
  }
}

class _TicketCard extends StatelessWidget {
  const _TicketCard({required this.ticket, required this.arabic});

  final FeedbackTicket ticket;
  final bool arabic;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final number = arabic ? 'رقم المتابعة' : 'Follow-up number';
    final code = arabic ? 'الرمز السري' : 'Secret code';
    Widget line(String label, String value) => Column(
      children: [
        Text(label, style: theme.textTheme.bodySmall),
        SelectableText(
          value,
          textDirection: TextDirection.ltr,
          textAlign: TextAlign.center,
          style: theme.textTheme.titleMedium,
        ),
        const SizedBox(height: AppSpacing.md),
      ],
    );
    return Column(
      key: const Key('feedback-ticket'),
      children: [
        line(number, ticket.ref),
        line(code, ticket.code),
        Text(
          arabic
              ? 'احفظهما الآن لتتابع رسالتك وترى الرد، من غير حساب. لن يظهرا مرة أخرى.'
              : 'Keep both now to follow your message and see the reply, without an account. They are not shown again.',
          textAlign: TextAlign.center,
        ),
        const SizedBox(height: AppSpacing.md),
        OutlinedButton.icon(
          key: const Key('feedback-ticket-copy'),
          onPressed: () async {
            final messenger = ScaffoldMessenger.of(context);
            await Clipboard.setData(
              ClipboardData(
                text: '$number: ${ticket.ref}\n$code: ${ticket.code}',
              ),
            );
            messenger.showSnackBar(
              SnackBar(content: Text(arabic ? 'نُسخا' : 'Copied')),
            );
          },
          icon: const Icon(Icons.copy_outlined),
          label: Text(arabic ? 'انسخ الاثنين' : 'Copy both'),
        ),
        TextButton.icon(
          onPressed: () => launchUrl(
            feedbackFollowPage(ticket.ref, arabic: arabic),
            mode: LaunchMode.externalApplication,
          ),
          icon: const Icon(Icons.open_in_new),
          label: Text(arabic ? 'صفحة المتابعة' : 'Follow-up page'),
        ),
        const SizedBox(height: AppSpacing.lg),
      ],
    );
  }
}
