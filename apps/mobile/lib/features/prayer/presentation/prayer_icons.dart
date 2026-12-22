import 'package:material_ui/material_ui.dart';

import '../domain/prayer_schedule.dart';

IconData prayerIcon(PrayerSlot slot) => switch (slot) {
  PrayerSlot.fajr => Icons.wb_twilight,
  PrayerSlot.sunrise => Icons.wb_sunny_outlined,
  PrayerSlot.dhuhr => Icons.light_mode_outlined,
  PrayerSlot.asr => Icons.filter_drama_outlined,
  PrayerSlot.maghrib => Icons.brightness_4_outlined,
  PrayerSlot.isha => Icons.nights_stay_outlined,
};
