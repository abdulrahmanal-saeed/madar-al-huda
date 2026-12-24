import 'dart:ui' as ui;

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../account/application/account_name.dart';
import '../data/academy_data.dart';
import '../data/academy_made_data.dart';
import '../data/academy_overview.dart';
import '../data/certificate_renderer.dart';
import '../data/certificate_sharer.dart';
import '../domain/academy_progress.dart';
import '../domain/certificate_content.dart';
import 'academy_widgets.dart';

/// Shows earned certificates on the Academy page when they can be issued or viewed.
class AcademyCertificates extends ConsumerStatefulWidget {
  const AcademyCertificates({super.key});

  static const Key sectionKey = ValueKey('academy-certificates');
  static const Key issueKey = ValueKey('academy-issue');
  static const Key shareKey = ValueKey('academy-share');
  static const Key previewKey = ValueKey('academy-certificate-preview');

  @override
  ConsumerState<AcademyCertificates> createState() =>
      _AcademyCertificatesState();
}

class _AcademyCertificatesState extends ConsumerState<AcademyCertificates> {
  bool _issuing = false;

  Future<void> _issue(AcademyCertificateOffer offer, String title) async {
    if (_issuing) return;
    setState(() => _issuing = true);
    try {
      final name = await showDialog<String>(
        context: context,
        builder: (_) => _IssueCertificateDialog(
          title: title,
          name: ref.read(accountNameProvider) ?? '',
        ),
      );
      if (name == null || !mounted) return;
      final store = await ref.read(academyUserStoreProvider.future);
      if (store == null) throw StateError('Certificate storage unavailable');
      await issueCertificate(
        store,
        offer,
        name: name,
        outline: await ref.read(academyMadeProvider.future),
      );
      if (mounted) ref.read(academyProgressVersionProvider.notifier).bump();
    } catch (_) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(context.l10n.academyCertificateIssueFailed)),
        );
      }
    } finally {
      if (mounted) setState(() => _issuing = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final certificates = ref.watch(academyCertificateShelfProvider).value;
    if (certificates == null ||
        (certificates.offers.isEmpty && certificates.issued.isEmpty)) {
      return const SizedBox.shrink();
    }
    final l10n = context.l10n;
    final outline = ref.watch(academyMadeProvider).asData?.value;
    return Padding(
      key: AcademyCertificates.sectionKey,
      padding: const EdgeInsets.only(bottom: AppSpacing.lg),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          AcademySectionHeading(l10n.academyCertificatesHeading),
          for (final record in certificates.issued)
            _IssuedCertificate(
              key: ValueKey(record.id),
              content: certificateContentFor(record),
            ),
          for (final offer in certificates.offers)
            _CertificateCard(
              title: academyCertificateScope(
                l10n,
                offer.kind,
                offer.scope,
                outline,
              ),
              actions: [
                FilledButton(
                  key: AcademyCertificates.issueKey,
                  onPressed: _issuing
                      ? null
                      : () => _issue(
                          offer,
                          academyCertificateScope(
                            l10n,
                            offer.kind,
                            offer.scope,
                            outline,
                          ),
                        ),
                  child: Text(l10n.academyIssueCertificate),
                ),
              ],
            ),
        ],
      ),
    );
  }
}

class _IssueCertificateDialog extends StatefulWidget {
  const _IssueCertificateDialog({required this.title, required this.name});

  final String title;

  /// Offered to begin with; the learner can change or clear it.
  final String name;

  @override
  State<_IssueCertificateDialog> createState() =>
      _IssueCertificateDialogState();
}

class _IssueCertificateDialogState extends State<_IssueCertificateDialog> {
  late final _name = TextEditingController(text: widget.name);

  @override
  void dispose() {
    _name.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    return AlertDialog(
      title: Text(widget.title),
      scrollable: true,
      content: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          TextField(
            controller: _name,
            maxLength: 100,
            decoration: InputDecoration(
              labelText: l10n.academyCertificateNameLabel,
            ),
          ),
          const SizedBox(height: AppSpacing.sm),
          Text(l10n.academyCertificateLocalNote),
        ],
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(context),
          child: Text(l10n.academyCancel),
        ),
        FilledButton(
          onPressed: () => Navigator.pop(context, _name.text),
          child: Text(l10n.academyIssueCertificate),
        ),
      ],
    );
  }
}

class _CertificateCard extends StatelessWidget {
  const _CertificateCard({
    required this.title,
    required this.actions,
    this.date,
  });

  final String title;
  final String? date;
  final List<Widget> actions;

  @override
  Widget build(BuildContext context) => Card(
    margin: const EdgeInsets.only(bottom: AppSpacing.sm),
    child: Padding(
      padding: const EdgeInsets.all(AppSpacing.lg),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Icon(
                Icons.workspace_premium_outlined,
                color: Theme.of(context).colorScheme.primary,
              ),
              const SizedBox(width: AppSpacing.md),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(title, style: Theme.of(context).textTheme.titleMedium),
                    if (date != null) Text(date!),
                  ],
                ),
              ),
            ],
          ),
          const SizedBox(height: AppSpacing.sm),
          Wrap(
            spacing: AppSpacing.sm,
            runSpacing: AppSpacing.xs,
            children: actions,
          ),
        ],
      ),
    ),
  );
}

class _IssuedCertificate extends ConsumerStatefulWidget {
  const _IssuedCertificate({required this.content, super.key});

  final CertificateContent content;

  @override
  ConsumerState<_IssuedCertificate> createState() => _IssuedCertificateState();
}

class _IssuedCertificateState extends ConsumerState<_IssuedCertificate> {
  bool _sharing = false;

  Future<void> _share() async {
    if (_sharing) return;
    setState(() => _sharing = true);
    final sharer = ref.read(certificateSharerProvider);
    final content = widget.content;
    try {
      final pdf = await certificatePdf(content);
      if (!mounted) return;
      final result = await sharer.share(pdf, certificateFileName(content.id));
      if (result == CertificateShareResult.unavailable) _shareError();
    } catch (_) {
      _shareError();
    } finally {
      if (mounted) setState(() => _sharing = false);
    }
  }

  void _shareError() {
    if (!mounted) return;
    ScaffoldMessenger.of(context)
        .showSnackBar(SnackBar(content: Text(context.l10n.academyShareFailed)));
  }

  @override
  Widget build(BuildContext context) {
    final content = widget.content;
    final l10n = context.l10n;
    final title = l10n.localeName == 'ar' ? content.scopeAr : content.scopeEn;
    return _CertificateCard(
      title: title,
      date: l10n.academyCertificateIssuedOn(
        _issuedDate(content, l10n.localeName),
      ),
      actions: [
        FilledButton.tonalIcon(
          key: AcademyCertificates.previewKey,
          onPressed: () => Navigator.of(context).push<void>(
            MaterialPageRoute(
              builder: (_) =>
                  _CertificatePreview(title: title, content: content),
            ),
          ),
          icon: const Icon(Icons.visibility_outlined),
          label: Text(l10n.academyPreviewCertificate),
        ),
        OutlinedButton.icon(
          key: AcademyCertificates.shareKey,
          onPressed: _sharing ? null : _share,
          icon: const Icon(Icons.picture_as_pdf_outlined),
          label: Text(l10n.academyShareCertificate),
        ),
      ],
    );
  }
}

class _CertificatePreview extends StatefulWidget {
  const _CertificatePreview({required this.title, required this.content});

  final String title;
  final CertificateContent content;

  @override
  State<_CertificatePreview> createState() => _CertificatePreviewState();
}

class _CertificatePreviewState extends State<_CertificatePreview> {
  ui.Image? _rendered;

  /// Null until asked: a wide certificate on a tall screen is turned, so it
  /// is large enough to read.
  bool? _turned;
  late final _image = _render();

  Future<ui.Image> _render() async {
    final image = await renderCertificateImage(widget.content);
    if (mounted) {
      _rendered = image;
    } else {
      image.dispose();
    }
    return image;
  }

  @override
  void dispose() {
    _rendered?.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final size = MediaQuery.sizeOf(context);
    final turned = _turned ?? size.height > size.width;
    return Scaffold(
      appBar: AppBar(
        title: Text(context.l10n.academyPreviewCertificate),
        actions: [
          IconButton(
            key: const ValueKey('academy-certificate-rotate'),
            tooltip: context.l10n.academyRotateCertificate,
            icon: const Icon(Icons.screen_rotation_outlined),
            onPressed: () => setState(() => _turned = !turned),
          ),
        ],
      ),
      body: SafeArea(
        child: FutureBuilder<ui.Image>(
          future: _image,
          builder: (context, snapshot) {
            if (snapshot.hasError) {
              return Center(child: Text(context.l10n.academyCouldNotLoad));
            }
            final image = snapshot.data;
            if (image == null) return const Center(child: MadarLoader());
            final content = widget.content;
            final localNote = context.l10n.academyCertificateLocalNote;
            final date = _issuedDate(content, context.l10n.localeName);
            return InteractiveViewer(
              maxScale: 5,
              child: SizedBox.expand(
                child: Semantics(
                  image: true,
                  label:
                      '${widget.title}. ${content.learnerName ?? ''} '
                      '$date. $localNote',
                  child: RotatedBox(
                    quarterTurns: turned ? 1 : 0,
                    child: RawImage(image: image, fit: BoxFit.contain),
                  ),
                ),
              ),
            );
          },
        ),
      ),
    );
  }
}

/// The day a certificate was issued, as an Arabic reader writes a date.
String _issuedDate(CertificateContent content, String language) =>
    language == 'ar'
    ? localizedDigits(
        DateFormat.yMMMMd('ar').format(content.issuedOn),
        language,
      )
    : content.dateText;
