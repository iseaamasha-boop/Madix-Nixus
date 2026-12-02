package org.madix.guard.sms

import org.madix.guard.core.Digits

/**
 * Parses an SMS command: "<prefix> <command> <sms code> [args]" (docs/PROTOCOL.md section 8,
 * full list in COMMANDS.md). Case-insensitive, Arabic or English words, Arabic-Indic digits.
 * The SMS code is checked by the caller against the PBKDF2 record; this class only parses.
 */
data class SmsCommand(
    val type: String,
    val code: String,
    val args: List<String>,
) {
    val firstArg: String? get() = args.firstOrNull()

    companion object {
        /** command word (Arabic or English) -> canonical type */
        private val WORDS = mapOf(
            "where" to "where", "مكان" to "where", "موقع" to "where", "وين" to "where",
            "track" to "track", "تتبع" to "track",
            "alarm" to "alarm", "صفارة" to "alarm", "صفاره" to "alarm",
            "lock" to "lock", "قفل" to "lock",
            "silent" to "silent", "صامت" to "silent",
            "lost" to "lost", "مسروق" to "lost",
            "guard" to "guard", "حراسة" to "guard", "حراسه" to "guard",
            "normal" to "normal", "عادي" to "normal",
            "status" to "status", "حالة" to "status", "حاله" to "status",
            "info" to "info", "معلومات" to "info",
            "msg" to "msg", "message" to "msg", "رسالة" to "msg", "رساله" to "msg",
            "photo" to "photo", "صورة" to "photo", "صوره" to "photo",
            "sync" to "sync", "مزامنة" to "sync", "مزامنه" to "sync",
            "wipedata" to "wipedata", "مسح-بيانات" to "wipedata",
            "wipe" to "wipe", "مسح" to "wipe",
            "help" to "help", "مساعدة" to "help", "مساعده" to "help",
        )

        val DANGER = setOf("wipe", "wipedata")

        /**
         * Returns the command when the message starts with the prefix and names a known command,
         * else null (so unrelated SMS are ignored silently).
         */
        fun parse(message: String, prefix: String): SmsCommand? {
            val normalized = Digits.toAscii(message.trim()).replace(Regex("\\s+"), " ")
            if (normalized.isEmpty()) return null
            val parts = normalized.split(" ")
            if (parts.size < 2) return null
            if (!parts[0].equals(prefix, ignoreCase = true)) return null
            val type = WORDS[parts[1].lowercase()] ?: return null
            // help needs no code; everything else: parts = prefix, cmd, code, args...
            if (type == "help") return SmsCommand(type, "", emptyList())
            if (parts.size < 3) return null
            val code = parts[2]
            val args = if (type == "msg") {
                // keep the rest of the message as one argument (spaces preserved)
                listOf(messageTail(normalized, parts, 3))
            } else {
                parts.drop(3)
            }
            return SmsCommand(type, code, args)
        }

        private fun messageTail(normalized: String, parts: List<String>, from: Int): String {
            if (parts.size <= from) return ""
            val head = parts.subList(0, from).joinToString(" ")
            return normalized.substring(head.length).trim()
        }
    }
}
