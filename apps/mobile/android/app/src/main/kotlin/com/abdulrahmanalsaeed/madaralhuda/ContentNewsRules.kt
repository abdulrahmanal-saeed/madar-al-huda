package com.abdulrahmanalsaeed.madaralhuda

import java.net.URI

/**
 * What the app decides about a notification by itself: its language, where it opens, which picture it may
 * load, and whether it waits for the end of the quiet hours. Nothing here touches Android, so it can be
 * tried without a phone (hosting/tests/content_news_rules.kt).
 */
internal object ContentNewsRules {
    const val WEEK_SECONDS = 604_800L
    private const val DAY = 24 * 60

    /** Screens every version knows; the older form of a notification names only these. */
    private val legacy = setOf("/home", "/quran", "/worship/adhkar", "/worship/adhkar/listen",
        "/worship/prayer-times", "/worship/ramadan", "/library", "/library/hadith",
        "/library/articles", "/library/fiqh", "/learning/lessons", "/learning/prophet-stories",
        "/settings/reminders", "/settings/downloads")
    private val screens = legacy + setOf("/quran/read", "/quran/recitations", "/quran/tafsir",
        "/quran/tafsir-journey", "/worship", "/worship/prayer-times/month", "/worship/travel",
        "/worship/qibla", "/worship/adhkar/morning", "/worship/adhkar/quran-duas", "/worship/daily-reading",
        "/worship/tasbih", "/worship/cairo-radio", "/academy", "/journeys", "/library/names",
        "/library/lessons", "/library/prophet-stories", "/search", "/memorize", "/zakat", "/settings/feedback")
    private val section = Regex("/library/s/[a-z0-9][a-z0-9-]{0,63}")
    private val episode = Regex("season=[a-z0-9][a-z0-9-]{0,63}(&episode=[1-9][0-9]{0,5})?")
    private val item = Regex("/academy/lesson/[A-Za-z0-9][A-Za-z0-9._-]{0,79}|/journeys/[a-z0-9][a-z0-9-]{0,63}")
    private val article = Regex("id=[a-z0-9][a-z0-9_-]{0,95}")
    private val picture = Regex("/uploads/m3/m-[a-f0-9]{32}\\.(png|jpg|webp)")

    fun validRoute(route: String): Boolean {
        if (route.length > 210 || route.any { it <= ' ' || it == '\\' } || ".." in route) return false
        val uri = runCatching { URI(route) }.getOrNull() ?: return false
        if (uri.scheme != null || uri.rawAuthority != null || uri.fragment != null) return false
        val path = uri.rawPath ?: return false
        val query = uri.rawQuery
        return when {
            path.matches(section) -> query == null || query.matches(episode)
            path == "/library/articles" -> query == null || query.matches(article)
            query != null -> false
            else -> path in screens || path.matches(item)
        }
    }

    /** The item itself, else its section, else Home: a message is never lost to a place this version does not know. */
    fun destination(route: String, fallback: String): String =
        listOf(route, fallback).firstOrNull(::validRoute) ?: "/home"

    /** The text in the app's own language. Blank when the message was not written in it: then it is not for this phone. */
    fun textFor(language: String, ar: String, en: String): String = (if (language == "ar") ar else en).trim()

    fun picturePath(path: String): String? = path.takeIf { it.matches(picture) }

    /** Minutes to wait until the quiet hours end; 0 when it is not quiet now. The hours may pass midnight. */
    fun quietFor(minute: Int, start: Int, end: Int): Int {
        if (start == end || minute !in 0 until DAY || start !in 0 until DAY || end !in 0 until DAY) return 0
        val quiet = if (start < end) minute in start until end else minute >= start || minute < end
        return if (quiet) (end - minute + DAY) % DAY else 0
    }

    fun fresh(created: Long, since: Long, now: Long): Boolean =
        created >= maxOf(since, now - WEEK_SECONDS) && created <= now + 300
}
