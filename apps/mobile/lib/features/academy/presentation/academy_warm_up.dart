import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../data/academy_path_data.dart';

/// Enabled by the phone app; tests and previews load the Academy on demand.
final academyWarmUpProvider = Provider<bool>((_) => false);

/// Loads the Academy a moment after launch, so its tab opens ready. Only
/// the lessons' text is fetched, never their audio or video, and the copy
/// saved on the device is used when there is one.
class AcademyWarmUp extends ConsumerStatefulWidget {
  const AcademyWarmUp({required this.child, super.key});

  final Widget child;

  @override
  ConsumerState<AcademyWarmUp> createState() => _AcademyWarmUpState();
}

class _AcademyWarmUpState extends ConsumerState<AcademyWarmUp> {
  ProviderSubscription<Object?>? _path;
  Timer? _timer;

  @override
  void initState() {
    super.initState();
    if (!ref.read(academyWarmUpProvider)) return;
    // After the first screen is drawn, so the launch is not slowed.
    _timer = Timer(const Duration(seconds: 2), _warm);
  }

  void _warm() {
    if (!mounted) return;
    _path = ref.listenManual(academyPathProvider, (_, _) {});
  }

  @override
  void dispose() {
    _timer?.cancel();
    _path?.close();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => widget.child;
}
