import 'package:flutter/material.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Persists the user's light/dark/system choice across launches.
class ThemeProvider extends ChangeNotifier {
  static const _key = 'theme_mode';
  static const _largeFontKey = 'large_font';

  ThemeMode _mode = ThemeMode.system;
  bool _largeFont = false;

  ThemeMode get mode => _mode;

  /// فونت بزرگ برای خواندن راحت‌تر کنار تنور؛ روی کل برنامه اعمال می‌شود.
  bool get largeFont => _largeFont;
  double get textScale => _largeFont ? 1.25 : 1.0;

  bool get isDark => _mode == ThemeMode.dark;

  String get label => switch (_mode) {
        ThemeMode.light => 'روشن',
        ThemeMode.dark => 'تاریک',
        ThemeMode.system => 'سیستم',
      };

  IconData get icon => switch (_mode) {
        ThemeMode.light => Icons.light_mode_rounded,
        ThemeMode.dark => Icons.dark_mode_rounded,
        ThemeMode.system => Icons.brightness_auto_rounded,
      };

  Future<void> load() async {
    final prefs = await SharedPreferences.getInstance();
    final stored = prefs.getString(_key);

    _mode = switch (stored) {
      'light' => ThemeMode.light,
      'dark' => ThemeMode.dark,
      _ => ThemeMode.system,
    };
    _largeFont = prefs.getBool(_largeFontKey) ?? false;

    notifyListeners();
  }

  Future<void> setLargeFont(bool value) async {
    _largeFont = value;
    notifyListeners();

    final prefs = await SharedPreferences.getInstance();
    await prefs.setBool(_largeFontKey, value);
  }

  Future<void> setMode(ThemeMode mode) async {
    _mode = mode;
    notifyListeners();

    final prefs = await SharedPreferences.getInstance();
    await prefs.setString(_key, mode.name);
  }

  /// Cycles system -> light -> dark, for the single-tap app-bar toggle.
  Future<void> cycle() => setMode(switch (_mode) {
        ThemeMode.system => ThemeMode.light,
        ThemeMode.light => ThemeMode.dark,
        ThemeMode.dark => ThemeMode.system,
      });
}
