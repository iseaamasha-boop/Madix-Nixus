package org.madix.guard.core

/** Arabic-Indic and Persian digits to ASCII, matching the server's ascii_digits(). */
object Digits {
    private val MAP = mapOf(
        '٠' to '0', '١' to '1', '٢' to '2', '٣' to '3', '٤' to '4', '٥' to '5', '٦' to '6', '٧' to '7', '٨' to '8', '٩' to '9',
        '۰' to '0', '۱' to '1', '۲' to '2', '۳' to '3', '۴' to '4', '۵' to '5', '۶' to '6', '۷' to '7', '۸' to '8', '۹' to '9',
    )

    fun toAscii(s: String): String {
        if (s.none { MAP.containsKey(it) }) return s
        val sb = StringBuilder(s.length)
        for (c in s) sb.append(MAP[c] ?: c)
        return sb.toString()
    }
}
