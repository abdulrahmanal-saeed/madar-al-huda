import 'package:material_ui/material_ui.dart';

/// The height that holds, at the reader's text size, what [height] holds at the
/// usual one. Android enlarges large sizes less than small ones, so scaling
/// the height itself as if it were a letter leaves the text too little room.
double textRoom(BuildContext context, double height) =>
    height * MediaQuery.textScalerOf(context).scale(12) / 12;
