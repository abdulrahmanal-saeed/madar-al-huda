import 'package:flutter/foundation.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

/// Features that need the phone app: background adhan and reminders, the
/// home-screen widget, the download center and in-app updates. The website
/// runs the same app without them.
bool get phoneOnlyFeatures => !kIsWeb || screenPreviewOfPhone;

/// Set only by the dashboard's private screen preview (main_screen.dart),
/// which shows in a browser what the phone app looks like.
bool screenPreviewOfPhone = false;

/// Where the website offers the Android app.
final appDownloadPage = Uri.https('quran.abdulrahmanalsaeed.com', '/download/');

/// On the website: a short card that the adhan, reminders and offline
/// reading come with the phone app, with a link to download it.
class WebAppBanner extends StatelessWidget {
  const WebAppBanner({super.key});

  @override
  Widget build(BuildContext context) {
    if (phoneOnlyFeatures) return const SizedBox.shrink();
    final arabic = Localizations.localeOf(context).languageCode == 'ar';
    final scheme = Theme.of(context).colorScheme;
    return Card(
      key: const Key('web-app-banner'),
      color: scheme.secondaryContainer,
      child: ListTile(
        leading: Icon(
          Icons.install_mobile_outlined,
          color: scheme.onSecondaryContainer,
        ),
        title: Text(
          arabic ? 'حمّل تطبيق مدار الهدى' : 'Get the Madar Al-Huda app',
          style: TextStyle(color: scheme.onSecondaryContainer),
        ),
        subtitle: Text(
          arabic
              ? 'للأذان والتذكيرات في وقتها، والقراءة والاستماع بدون إنترنت.'
              : 'For the adhan and reminders on time, and reading and listening offline.',
          style: TextStyle(color: scheme.onSecondaryContainer),
        ),
        trailing: Icon(Icons.open_in_new, color: scheme.onSecondaryContainer),
        onTap: () => launchUrl(appDownloadPage, webOnlyWindowName: '_self'),
      ),
    );
  }
}
