import 'package:material_ui/material_ui.dart';

/// The symbols a signed configuration may name (`SCREEN_ICONS` in
/// `hosting/admin/screens.php`): the outline, and the filled one for the tab
/// that is open. A name outside this list refuses the configuration.
const m3Icons = <String, (IconData outline, IconData filled)>{
  'menu_book': (Icons.menu_book_outlined, Icons.menu_book),
  'explore': (Icons.explore_outlined, Icons.explore),
  'radio': (Icons.radio_outlined, Icons.radio),
  'school': (Icons.school_outlined, Icons.school),
  'balance': (Icons.balance_outlined, Icons.balance),
  'people': (Icons.people_outline, Icons.people),
  'touch_app': (Icons.touch_app_outlined, Icons.touch_app),
  'psychology': (Icons.psychology_outlined, Icons.psychology),
  'wb_twilight': (Icons.wb_twilight_outlined, Icons.wb_twilight),
  'format_quote': (Icons.format_quote_outlined, Icons.format_quote),
  'auto_stories': (Icons.auto_stories_outlined, Icons.auto_stories),
  'notifications': (Icons.notifications_outlined, Icons.notifications),
  'search': (Icons.search_outlined, Icons.search),
  'insights': (Icons.insights_outlined, Icons.insights),
  'calculate': (Icons.calculate_outlined, Icons.calculate),
  'nightlight': (Icons.nightlight_outlined, Icons.nightlight),
  'book': (Icons.book_outlined, Icons.book),
  'schedule': (Icons.schedule_outlined, Icons.schedule),
  'headphones': (Icons.headphones_outlined, Icons.headphones),
  'home': (Icons.home_outlined, Icons.home),
  'local_library': (Icons.local_library_outlined, Icons.local_library),
  'mosque': (Icons.mosque_outlined, Icons.mosque),
  'favorite': (Icons.favorite_outline, Icons.favorite),
  'star': (Icons.star_outline, Icons.star),
  'public': (Icons.public_outlined, Icons.public),
  'video_library': (Icons.video_library_outlined, Icons.video_library),
  'volunteer_activism': (
    Icons.volunteer_activism_outlined,
    Icons.volunteer_activism,
  ),
  'celebration': (Icons.celebration_outlined, Icons.celebration),
  'tour': (Icons.tour_outlined, Icons.tour),
  'download': (Icons.download_outlined, Icons.download),
  'person': (Icons.person_outline, Icons.person),
  'lightbulb': (Icons.lightbulb_outline, Icons.lightbulb),
};
