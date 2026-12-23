package com.abdulrahmanalsaeed.madaralhuda

/* M6-06: ContentNewsRules without a phone. Run by content_news_rules_check.py with the compiler Gradle already has. */
private fun ok(value: Boolean, message: String) { if (!value) throw IllegalStateException("FAILED: $message") }

fun main() {
    val r = ContentNewsRules
    for (route in listOf("/home", "/academy", "/academy/lesson/FND-AQD-001", "/journeys/ramadan-v2", "/library/articles?id=patience", "/library/articles", "/library/s/seerah?season=s1&episode=3"))
        ok(r.validRoute(route), "$route opens")
    for (route in listOf("", "home", "//evil.example/x", "https://evil.example", "/academy/lesson/", "/academy/lesson/../../settings", "/academy/lesson/a/b", "/academy?x=1", "/journeys/A", "/settings/account",
        "/library/articles?id=x&y=1", "/library/articles?url=https://evil.example", "/library/s/x?season=", "/home#x", "/home ", "/admin", "/academy/lesson/a%2F..", "/journeys/" + "a".repeat(80)))
        ok(!r.validRoute(route), "$route is refused")
    ok(r.destination("/academy/lesson/FND-1", "/academy") == "/academy/lesson/FND-1", "the item")
    ok(r.destination("/new/place/1", "/academy") == "/academy", "a place this version does not know opens its section")
    ok(r.destination("https://evil.example", "javascript:1") == "/home", "nothing outside the app is opened")
    ok(r.textFor("ar", "نص", "text") == "نص" && r.textFor("en", "نص", "text") == "text", "each phone its own language")
    ok(r.textFor("en", "نص", "") == "", "a message not written in the phone's language has no text for it")
    ok(r.picturePath("/uploads/m3/m-" + "a".repeat(32) + ".png") != null, "a picture of the media centre")
    for (path in listOf("", "https://evil.example/a.png", "/uploads/m3/../x.png", "/uploads/m3/m-" + "a".repeat(32) + ".svg", "//evil.example/uploads/m3/m-" + "a".repeat(32) + ".png"))
        ok(r.picturePath(path) == null, "$path is no picture")
    ok(r.quietFor(23 * 60, 23 * 60, 6 * 60) == 7 * 60, "from the first minute")
    ok(r.quietFor(2 * 60, 23 * 60, 6 * 60) == 4 * 60, "past midnight")
    ok(r.quietFor(6 * 60, 23 * 60, 6 * 60) == 0 && r.quietFor(22 * 60 + 59, 23 * 60, 6 * 60) == 0, "not at the end, nor before")
    ok(r.quietFor(14 * 60, 13 * 60, 15 * 60) == 60 && r.quietFor(16 * 60, 13 * 60, 15 * 60) == 0, "hours inside one day")
    ok(r.quietFor(5, 60, 60) == 0, "no hours, never quiet")
    val now = 1_800_000_000L
    ok(r.fresh(now, now - 10, now) && !r.fresh(now - 20, now - 10, now), "nothing from before the user allowed them")
    ok(!r.fresh(now - 8 * 86400, 0, now) && !r.fresh(now + 900, 0, now), "nothing older than a week, nothing from the future")
    println("Content news rules passed.")
}
